<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Http;

use DateTimeImmutable;
use JsonException;
use OpenMapsight\pulpjobs\Console\JobsOverview;
use OpenMapsight\pulpjobs\JobDefinition;
use OpenMapsight\pulpjobs\JobRegistry;
use OpenMapsight\pulpjobs\RunStatus;
use OpenMapsight\pulpjobs\Store\JobStore;
use Throwable;

/**
 * JSON API for job dashboards:
 *
 * | Request                          | Gives                                       |
 * | -------------------------------- | ------------------------------------------- |
 * | `GET jobs`                       | Every job with its state and last run       |
 * | `GET jobs/{job}`                 | One job and its recent runs                 |
 * | `GET jobs/{job}/runs?limit=N`    | Recent runs, without output                 |
 * | `GET jobs/{job}/runs/{run}`      | One run with its output                     |
 * | `POST jobs/{job}/run`            | Starts a run (`{"options": {…}}` optional)  |
 * | `POST jobs/{job}/pause`, `resume`| Pauses or resumes the scheduled runs        |
 *
 * Who may see the jobs is up to the host. Whether they may also run, pause and resume them is passed
 * to `handle()` as `$canOperate`. POST requests must send JSON (`Content-Type: application/json`),
 * which browsers do not allow across sites without CORS, so a page elsewhere cannot use a visitor's
 * session or basic auth to run jobs. Hosts with their own CSRF protection keep it as well.
 */
final readonly class JobsApi
{
    private JobsOverview $overview;

    /**
     * @param ?string $timezone For next-run times (default: PHP's default time zone).
     * @param int $runs Runs per job in the job details.
     */
    public function __construct(
        private JobRegistry $registry,
        private JobStore $store,
        private RunStarter $starter,
        private ?string $timezone = null,
        private int $runs = 20,
    ) {
        $this->overview = new JobsOverview($registry, $store);
    }

    public function handle(HttpRequest $request, bool $canOperate = false): HttpResponse
    {
        $parts = array_map(rawurldecode(...), array_values(array_filter(
            explode('/', trim($request->path, '/')),
            static fn(string $part): bool => $part !== '',
        )));

        try {
            if ($parts === [] || $parts === ['jobs']) {
                return $this->expect($request, 'GET') ?? HttpResponse::json(200, [
                    'jobs' => $this->overview->jobs(null, $this->timezone),
                    'canOperate' => $canOperate,
                    'serverTime' => (new DateTimeImmutable())->format(DATE_RFC3339),
                    'timezone' => $this->timezone ?? date_default_timezone_get(),
                ]);
            }

            if ($parts[0] !== 'jobs' || count($parts) > 4) {
                return HttpResponse::error(404, 'Not found.');
            }

            $definition = $this->definition($parts[1]);
            if (!$definition instanceof JobDefinition) {
                return HttpResponse::error(404, sprintf('There is no job "%s".', $parts[1]));
            }

            return match (true) {
                count($parts) === 2 => $this->expect($request, 'GET') ?? $this->job($definition, $canOperate),
                $parts[2] === 'runs' && count($parts) === 3 => $this->expect($request, 'GET') ?? $this->runs($definition, $request),
                $parts[2] === 'runs' => $this->expect($request, 'GET') ?? $this->run($definition, $parts[3]),
                count($parts) === 3 && in_array($parts[2], ['run', 'pause', 'resume'], true) => $this->expect($request, 'POST')
                    ?? $this->operate($definition, $parts[2], $request, $canOperate),
                default => HttpResponse::error(404, 'Not found.'),
            };
        } catch (JsonException $exception) {
            return HttpResponse::error(500, 'The response could not be encoded: ' . $exception->getMessage());
        }
    }

    private function definition(string $name): ?JobDefinition
    {
        return $this->registry->has($name) ? $this->registry->get($name) : null;
    }

    private function expect(HttpRequest $request, string $method): ?HttpResponse
    {
        if ($request->method === $method || ($method === 'GET' && $request->method === 'HEAD')) {
            return null;
        }

        return HttpResponse::error(405, sprintf('Use %s.', $method), ['Allow' => $method]);
    }

    private function job(JobDefinition $definition, bool $canOperate): HttpResponse
    {
        return HttpResponse::json(200, [
            'job' => $this->overview->job($definition, null, $this->timezone),
            'runs' => array_map(JobsOverview::summary(...), $this->store->recentRuns($definition->name, $this->runs)),
            'canOperate' => $canOperate,
        ]);
    }

    private function runs(JobDefinition $definition, HttpRequest $request): HttpResponse
    {
        $limit = $request->query['limit'] ?? $this->runs;
        if (!is_numeric($limit) || (int) $limit < 1 || (int) $limit > 500) {
            return HttpResponse::error(400, 'limit must be a number from 1 to 500.');
        }

        return HttpResponse::json(200, [
            'runs' => array_map(JobsOverview::summary(...), $this->store->recentRuns($definition->name, (int) $limit)),
        ]);
    }

    private function run(JobDefinition $definition, string $id): HttpResponse
    {
        foreach ($this->store->recentRuns($definition->name, 1000) as $run) {
            if ($run->id === $id) {
                return HttpResponse::json(200, ['run' => $run->toArray()]);
            }
        }

        return HttpResponse::error(404, sprintf('There is no run "%s" of "%s" in the history.', $id, $definition->name));
    }

    private function operate(JobDefinition $definition, string $action, HttpRequest $request, bool $canOperate): HttpResponse
    {
        if (!$canOperate) {
            return HttpResponse::error(403, 'You may view the jobs, but not run, pause or resume them.');
        }

        if (!str_starts_with(strtolower((string) $request->header('Content-Type')), 'application/json')) {
            return HttpResponse::error(415, 'Send the request as application/json.');
        }

        $options = $this->options($request->body);
        if ($options === null) {
            return HttpResponse::error(400, 'The body must be a JSON object, optionally with "options": {"name": "value"}.');
        }

        if ($action === 'run') {
            if ($this->store->lastRun($definition->name)?->status === RunStatus::Running) {
                return HttpResponse::error(409, sprintf('"%s" is running already.', $definition->name));
            }

            try {
                $this->starter->start($definition->name, $options);
            } catch (Throwable $exception) {
                return HttpResponse::error(500, $exception->getMessage());
            }

            return HttpResponse::json(202, ['job' => $this->overview->job($definition, null, $this->timezone)]);
        }

        $this->store->setPaused($definition->name, $action === 'pause');

        return HttpResponse::json(200, ['job' => $this->overview->job($definition, null, $this->timezone)]);
    }

    /**
     * @return ?array<string, string>
     */
    private function options(string $body): ?array
    {
        if (trim($body) === '') {
            return [];
        }

        try {
            $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            return null;
        }

        $options = $data['options'] ?? [];
        if (!is_array($options) || ($options !== [] && array_is_list($options))) {
            return null;
        }

        $result = [];
        foreach ($options as $name => $value) {
            if (!is_scalar($value) || !preg_match('/^[A-Za-z0-9_.-]+$/', (string) $name)) {
                return null;
            }

            $result[(string) $name] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        return $result;
    }

}
