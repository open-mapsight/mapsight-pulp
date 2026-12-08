<?php

declare(strict_types=1);

require_once __DIR__ . '/PulpMonitorTestCase.php';

use OpenMapsight\pulpjobs\Store\InMemoryJobStore;
use OpenMapsight\pulpmonitor\Alert;
use OpenMapsight\pulpmonitor\AlertKind;
use OpenMapsight\pulpmonitor\AlertRule;
use OpenMapsight\pulpmonitor\AlertState;
use OpenMapsight\pulpmonitor\AlertTracker;
use OpenMapsight\pulpmonitor\Check\Check;
use OpenMapsight\pulpmonitor\FeedDefinition;
use OpenMapsight\pulpmonitor\FeedRegistry;
use OpenMapsight\pulpmonitor\Monitor;
use OpenMapsight\pulpmonitor\Observation;
use OpenMapsight\pulpmonitor\Sample;
use OpenMapsight\pulpmonitor\Status;
use OpenMapsight\pulpmonitor\Store\FileMonitorStore;
use OpenMapsight\pulpmonitor\Store\InMemoryMonitorStore;
use OpenMapsight\pulpmonitor\Transport\AlertTransport;
use OpenMapsight\pulpmonitor\Transport\OutboxTransport;

final class PulpMonitorAlertsTest extends PulpMonitorTestCase
{
    public function testEvaluatesThresholds(): void
    {
        $feed = new FeedDefinition('example', new PulpMonitorTestCheck(), warningAge: 900, errorAge: 3600, minFeatures: 5);
        $at = self::time('2027-01-15T10:00:00+00:00');
        $evaluate = static fn(?string $updated, ?int $features = 10, ?string $failure = null): Sample => Sample::evaluate(
            $feed,
            new Observation($updated !== null ? self::time($updated) : null, $features, $failure),
            $at,
        );

        $ok = $evaluate('2027-01-15T09:50:00+00:00');
        $this->assertSame(Status::Ok, $ok->status);
        $this->assertNull($ok->message);
        $this->assertSame(600, $ok->age());

        $warning = $evaluate('2027-01-15T09:40:00+00:00');
        $this->assertSame(Status::Warning, $warning->status);
        $this->assertSame('Last updated 20m ago; the limit is 15m.', $warning->message);

        $error = $evaluate('2027-01-15T08:30:00+00:00');
        $this->assertSame(Status::Error, $error->status);
        $this->assertSame('Last updated 1h 30m ago; the limit is 1h.', $error->message);
        $this->assertSame('Last updated over 1h ago; the limit is 1h.', $evaluate('2027-01-15T08:59:55+00:00')->message);

        $this->assertSame('3 features; at least 5 expected.', $evaluate('2027-01-15T09:59:00+00:00', 3)->message);
        $this->assertSame('The check reported no feature count.', $evaluate('2027-01-15T09:59:00+00:00', null)->message);
        $this->assertSame('The check reported no timestamp.', $evaluate(null)->message);
        $this->assertSame('a.geojson is missing.', $evaluate(null, null, 'a.geojson is missing.')->message);
        $this->assertSame(Status::Ok, $evaluate('2027-01-15T10:05:00+00:00')->status, 'A timestamp in the future counts as fresh.');
    }

    public function testRaisesOneOutageAfterEnoughFailuresAndARecovery(): void
    {
        $feed = new FeedDefinition('example', new PulpMonitorTestCheck(), alert: new AlertRule(after: 3));
        $state = new AlertState();
        $kinds = [];
        foreach ([Status::Error, Status::Warning, Status::Error, Status::Error, Status::Error, Status::Error, Status::Ok, Status::Ok] as $minute => $status) {
            $sample = new Sample('example', self::time(sprintf('2027-01-15T10:%02d:00+00:00', $minute)), $status, message: 'broken');
            [$state, $alert] = AlertTracker::next($feed, $state, $sample);
            $kinds[] = $alert?->kind->value;
        }

        // The warning ends the first streak, because the rule alerts on errors only.
        $this->assertSame([null, null, null, null, 'outage', null, 'recovery', null], $kinds);
        $this->assertEquals(new AlertState(), $state);
    }

    public function testOutageAlertsCarryTheStreak(): void
    {
        $feed = new FeedDefinition('example', new PulpMonitorTestCheck(), title: 'Example parking', job: 'parking', alert: new AlertRule(after: 2, on: Status::Warning));
        $first = new Sample('example', self::time('2027-01-15T10:00:00+00:00'), Status::Warning, message: 'Last updated 20m ago; the limit is 15m.');
        $second = new Sample('example', self::time('2027-01-15T10:05:00+00:00'), Status::Error, self::time('2027-01-15T08:00:00+00:00'), 12, 'Last updated 2h 5m ago; the limit is 1h.');

        [$state] = AlertTracker::next($feed, new AlertState(), $first);
        [$state, $alert] = AlertTracker::next($feed, $state, $second);

        $this->assertInstanceOf(Alert::class, $alert);
        $this->assertSame(AlertKind::Outage, $alert->kind);
        $this->assertSame(2, $alert->failures);
        $this->assertEquals(self::time('2027-01-15T10:00:00+00:00'), $alert->since);
        $this->assertTrue($state->alerting);
        $this->assertSame('Error: Example parking', $alert->subject());
        $this->assertStringContainsString('Problem: Last updated 2h 5m ago; the limit is 1h.', $alert->text());
        $this->assertStringContainsString('(2 checks in a row)', $alert->text());
        $this->assertStringContainsString('Features: 12', $alert->text());
        $this->assertStringContainsString('Producing job: parking', $alert->text());
    }

    public function testDisabledRulesAndMissingTransportsTrackWithoutAlerting(): void
    {
        $sample = new Sample('example', self::time('2027-01-15T10:00:00+00:00'), Status::Error);
        $disabled = new FeedDefinition('example', new PulpMonitorTestCheck(), alert: AlertRule::disabled());
        $enabled = new FeedDefinition('example', new PulpMonitorTestCheck(), alert: new AlertRule(after: 1));

        [$state, $alert] = AlertTracker::next($disabled, new AlertState(), $sample);
        $this->assertNull($alert);
        $this->assertSame(1, $state->failures);
        $this->assertFalse($state->alerting);

        [$state, $alert] = AlertTracker::next($enabled, new AlertState(), $sample, false);
        $this->assertNull($alert);
        $this->assertFalse($state->alerting);
    }

    public function testRecoveryCanBeTurnedOff(): void
    {
        $feed = new FeedDefinition('example', new PulpMonitorTestCheck(), alert: new AlertRule(after: 1, recovery: false));

        [$state, $alert] = AlertTracker::next($feed, new AlertState(3, self::time('2027-01-15T09:00:00+00:00'), true), new Sample('example', self::time('2027-01-15T10:00:00+00:00'), Status::Ok));

        $this->assertNull($alert);
        $this->assertEquals(new AlertState(), $state);
    }

    public function testMonitorRecordsSamplesAndSendsAlerts(): void
    {
        $check = new PulpMonitorTestCheck();
        $feeds = new FeedRegistry([
            new FeedDefinition('example', $check, errorAge: 3600, alert: new AlertRule(after: 2)),
            new FeedDefinition('broken', new PulpMonitorTestCheck(), alert: new AlertRule(after: 1)),
        ]);
        $feeds->get('broken')->check->throw = new RuntimeException('disk unavailable');
        $transport = new PulpMonitorRecordingTransport();
        $store = new InMemoryMonitorStore();
        $now = self::time('2027-01-15T10:00:00+00:00');
        $monitor = new Monitor($feeds, $store, $transport, clock: static function () use (&$now): DateTimeImmutable {
            return $now;
        });

        $check->next = new Observation(self::time('2027-01-15T07:00:00+00:00'), 4);
        $first = $monitor->run();
        $this->assertSame(Status::Error, $first->samples['example']->status);
        $this->assertSame('The check failed: disk unavailable', $first->samples['broken']->message);
        $this->assertSame(['broken:outage'], $transport->sent());
        $this->assertSame(['error' => 2], $first->counts());
        $this->assertSame(1, $store->alertState('example')->failures);
        $this->assertEquals($now, $store->lastRunAt());

        $now = self::time('2027-01-15T10:05:00+00:00');
        $monitor->run();
        $this->assertSame(['broken:outage', 'example:outage'], $transport->sent());

        $now = self::time('2027-01-15T10:10:00+00:00');
        $check->next = new Observation(self::time('2027-01-15T10:08:00+00:00'), 4);
        $third = $monitor->run();
        $this->assertSame(Status::Ok, $third->samples['example']->status);
        $this->assertSame(['broken:outage', 'example:outage', 'example:recovery'], $transport->sent());
        $this->assertCount(3, $store->history('example', self::time('2027-01-15T00:00:00+00:00')));
        $this->assertFalse($store->alertState('example')->alerting);
        $this->assertTrue($store->alertState('broken')->alerting);
    }

    public function testMonitorRetriesAlertsTheTransportCouldNotSend(): void
    {
        $check = new PulpMonitorTestCheck();
        $check->next = Observation::failure('gone');
        $feeds = new FeedRegistry([new FeedDefinition('example', $check, alert: new AlertRule(after: 1))]);
        $transport = new PulpMonitorRecordingTransport();
        $transport->fail = true;
        $store = new InMemoryMonitorStore();
        $monitor = new Monitor($feeds, $store, $transport);

        $run = $monitor->run();
        $this->assertSame(['example' => 'mail server down'], $run->failedAlerts);
        $this->assertSame(1, $store->alertState('example')->failures);
        $this->assertFalse($store->alertState('example')->alerting);

        $transport->fail = false;
        $monitor->run();
        $this->assertSame(['example:outage'], $transport->sent());
        $this->assertTrue($store->alertState('example')->alerting);

        // A failed recovery keeps the outage open, so the next run tries the recovery again.
        $check->next = new Observation(new DateTimeImmutable(), 1);
        $transport->fail = true;
        $monitor->run();
        $this->assertTrue($store->alertState('example')->alerting);
        $transport->fail = false;
        $monitor->run();
        $this->assertSame(['example:outage', 'example:recovery'], $transport->sent());
        $this->assertFalse($store->alertState('example')->alerting);
    }

    public function testFeedsOfPausedJobsRaiseNoAlerts(): void
    {
        $check = new PulpMonitorTestCheck();
        $check->next = Observation::failure('gone');
        $feeds = new FeedRegistry([new FeedDefinition('example', $check, job: 'parking', alert: new AlertRule(after: 1))]);
        $jobs = new InMemoryJobStore();
        $jobs->setPaused('parking', true);
        $transport = new PulpMonitorRecordingTransport();
        $store = new InMemoryMonitorStore();
        $monitor = new Monitor($feeds, $store, $transport, $jobs);

        $run = $monitor->run();
        $this->assertTrue($run->samples['example']->paused);
        $this->assertSame(Status::Error, $run->samples['example']->status);
        $this->assertSame([], $transport->sent());
        $this->assertSame(0, $store->alertState('example')->failures);

        $jobs->setPaused('parking', false);
        $monitor->run();
        $this->assertSame(['example:outage'], $transport->sent());
    }

    public function testOutboxWritesMails(): void
    {
        $outbox = $this->directory . '/outbox';
        $transport = new OutboxTransport($outbox, 'monitor@example.org', ['ops@example.org'], clock: static fn(): DateTimeImmutable => self::time('2027-01-15T10:00:00+00:00'));
        $feed = new FeedDefinition('example', new PulpMonitorTestCheck(), title: 'Ölpreise – Übersicht');
        $sample = new Sample('example', self::time('2027-01-15T10:00:00+00:00'), Status::Error, message: 'example.geojson is missing.');

        $transport->send(new Alert(AlertKind::Outage, $feed, $sample, self::time('2027-01-15T09:50:00+00:00'), 2));

        $files = glob($outbox . '/*.eml') ?: [];
        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('#/20270115T100000-example-outage-[0-9a-f]{8}\.eml$#', $files[0]);
        $mail = (string) file_get_contents($files[0]);
        [$head, $body] = explode("\r\n\r\n", $mail, 2);
        $this->assertStringContainsString("From: monitor@example.org\r\n", $head);
        $this->assertStringContainsString("To: ops@example.org\r\n", $head);
        $this->assertStringContainsString("Date: Fri, 15 Jan 2027 10:00:00 +0000\r\n", $head);
        $this->assertStringEndsWith("\r\nX-Pulp-Monitor-Alert: outage", $head);
        $this->assertMatchesRegularExpression('/^Message-ID: <20270115100000\.[0-9a-f]{16}@example\.org>\r$/m', $head);
        $this->assertSame('[Feed monitor] Error: Ölpreise – Übersicht', iconv_mime_decode((string) preg_replace('/^.*^Subject: (.*?)\r$.*$/ms', '$1', $head), 0, 'UTF-8'));
        $this->assertStringContainsString('Problem: example.geojson is missing.', quoted_printable_decode($body));
        $this->assertSame([], glob($outbox . '/.*.tmp') ?: []);
        clearstatcache(true, $outbox);
        $this->assertSame(0, fileperms($outbox) & 0o002, 'The outbox directory must not be world-writable.');
    }

    public function testAlertAndOutboxFormatAllTimesInOneTimezone(): void
    {
        $berlin = new DateTimeZone('Europe/Berlin');
        $feed = new FeedDefinition('example', new PulpMonitorTestCheck());
        $sample = new Sample(
            'example',
            new DateTimeImmutable('2027-01-15 10:00:00', $berlin),
            Status::Error,
            self::time('2027-01-15T07:00:00Z'),
            10,
            'stale',
        );
        $alert = new Alert(AlertKind::Outage, $feed, $sample, self::time('2027-01-15T09:50:00+01:00'), 3);

        $text = $alert->text($berlin);
        $this->assertStringContainsString('Failing since: 2027-01-15 09:50:00 CET (3 checks in a row)', $text);
        $this->assertStringContainsString('Last update: 2027-01-15 08:00:00 CET (2h ago)', $text);
        $this->assertStringContainsString('Checked at: 2027-01-15 10:00:00 CET', $text);
        $this->assertStringNotContainsString('GMT+', $text);

        $outbox = $this->directory . '/tz-outbox';
        $transport = new OutboxTransport($outbox, 'monitor@example.org', ['ops@example.org'], clock: static fn(): DateTimeImmutable => self::time('2027-01-15T09:00:00+00:00'), timezone: $berlin);
        $transport->send($alert);

        $files = glob($outbox . '/*.eml') ?: [];
        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('#/20270115T100000-example-outage-[0-9a-f]{8}\.eml$#', $files[0]);
        $mail = (string) file_get_contents($files[0]);
        $this->assertStringContainsString("Date: Fri, 15 Jan 2027 10:00:00 +0100\r\n", $mail);
        $this->assertStringContainsString('Last update: 2027-01-15 08:00:00 CET (2h ago)', quoted_printable_decode($mail));
    }

    public function testMonitorHoldsStoreLockDuringRun(): void
    {
        $stateDir = $this->directory . '/state';
        $check = new class ($stateDir) implements Check {
            public bool $locked = false;

            public function __construct(private readonly string $stateDir) {}

            public function observe(): Observation
            {
                $handle = fopen($this->stateDir . '/monitor.lock', 'c');
                if (is_resource($handle)) {
                    $this->locked = !flock($handle, LOCK_EX | LOCK_NB);
                    flock($handle, LOCK_UN);
                    fclose($handle);
                }

                return new Observation(new DateTimeImmutable('2027-01-15T10:00:00+00:00'), 1);
            }

            public function countsFeatures(): bool
            {
                return true;
            }

            public function hasTimestamp(): bool
            {
                return true;
            }
        };

        $monitor = new Monitor(new FeedRegistry([new FeedDefinition('example', $check)]), new FileMonitorStore($stateDir));
        $monitor->run();

        $this->assertTrue($check->locked, 'Monitor::run() should hold monitor.lock across checks and record().');
    }

    public function testOutboxUsesTheFeedsRecipientsAndNeedsSome(): void
    {
        $transport = new OutboxTransport($this->directory, 'monitor@example.org');
        $sample = new Sample('example', self::time('2027-01-15T10:00:00+00:00'), Status::Ok);

        $transport->send(new Alert(AlertKind::Recovery, new FeedDefinition('example', new PulpMonitorTestCheck(), alert: new AlertRule(recipients: ['data@example.org'])), $sample, null, 3));
        $mail = (string) file_get_contents((glob($this->directory . '/*.eml') ?: [''])[0]);
        $this->assertStringContainsString("To: data@example.org\r\n", $mail);
        $this->assertStringContainsString("Subject: [Feed monitor] Recovered: example\r\n", $mail);

        $this->expectExceptionMessage('Feed "example" has no alert recipients and the outbox has no default ones.');
        $transport->send(new Alert(AlertKind::Outage, new FeedDefinition('example', new PulpMonitorTestCheck()), $sample, null, 1));
    }

    public function testOutboxRejectsInvalidAddresses(): void
    {
        $this->expectExceptionMessage("\"monitor@example.org\nBcc: x@example.org\" is not a mail address.");
        new OutboxTransport($this->directory, "monitor@example.org\nBcc: x@example.org");
    }
}

final class PulpMonitorRecordingTransport implements AlertTransport
{
    public bool $fail = false;

    /** @var list<Alert> */
    public array $alerts = [];

    public function send(Alert $alert): void
    {
        if ($this->fail) {
            throw new RuntimeException('mail server down');
        }

        $this->alerts[] = $alert;
    }

    /**
     * @return list<string>
     */
    public function sent(): array
    {
        return array_map(static fn(Alert $alert): string => $alert->feed->name . ':' . $alert->kind->value, $this->alerts);
    }
}
