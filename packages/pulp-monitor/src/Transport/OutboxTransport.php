<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Transport;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OpenMapsight\pulpmonitor\Alert;
use OpenMapsight\pulpmonitor\Files;
use RuntimeException;

/**
 * Writes each alert as an RFC 5322 mail (`.eml`) into a directory, for hosts where another
 * process delivers mail, such as a mail transfer agent's pickup directory or a sidecar that
 * forwards the files. Files appear atomically; the transport never sends anything itself.
 */
final readonly class OutboxTransport implements AlertTransport
{
    /** @var Closure(): DateTimeImmutable */
    private Closure $clock;

    /**
     * @param list<string> $to Recipients for feeds without their own.
     * @param ?Closure(): DateTimeImmutable $clock
     * @param ?DateTimeZone $timezone Time zone for dates in headers and body (default: PHP's).
     */
    public function __construct(
        private string $directory,
        private string $from,
        private array $to = [],
        private string $subjectPrefix = '[Feed monitor]',
        ?Closure $clock = null,
        private ?DateTimeZone $timezone = null,
    ) {
        foreach ([$from, ...$to] as $address) {
            if (!is_string($address) || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                throw new InvalidArgumentException(sprintf('"%s" is not a mail address.', is_string($address) ? $address : get_debug_type($address)));
            }
        }

        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', $timezone);
    }

    public function send(Alert $alert): void
    {
        $to = $alert->recipients() !== [] ? $alert->recipients() : $this->to;
        if ($to === []) {
            throw new RuntimeException(sprintf('Feed "%s" has no alert recipients and the outbox has no default ones.', $alert->feed->name));
        }

        $now = ($this->clock)();
        if ($this->timezone instanceof DateTimeZone) {
            $now = $now->setTimezone($this->timezone);
        }

        $id = bin2hex(random_bytes(8));
        $domain = substr($this->from, (int) strrpos($this->from, '@') + 1);
        $subject = trim($this->subjectPrefix . ' ' . $alert->subject());

        $headers = [
            'Date' => $now->format(DATE_RFC2822),
            'From' => $this->from,
            'To' => implode(', ', $to),
            'Subject' => $this->encodeHeader($subject),
            'Message-ID' => sprintf('<%s.%s@%s>', $now->format('YmdHis'), $id, $domain),
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => 'quoted-printable',
            'Auto-Submitted' => 'auto-generated',
            'X-Pulp-Monitor-Feed' => $alert->feed->name,
            'X-Pulp-Monitor-Alert' => $alert->kind->value,
        ];

        $message = '';
        foreach ($headers as $name => $value) {
            $message .= $name . ': ' . str_replace(["\r", "\n"], '', $value) . "\r\n";
        }

        $body = str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $alert->text($this->timezone)));
        $message .= "\r\n" . quoted_printable_encode($body);

        $name = sprintf('%s-%s-%s-%s.eml', $now->format('Ymd\THis'), $alert->feed->name, $alert->kind->value, substr($id, 0, 8));
        Files::writeAtomically(rtrim($this->directory, '/') . '/' . $name, $message, 0o644, 0o755);
    }

    private function encodeHeader(string $value): string
    {
        $value = str_replace(["\r", "\n"], ' ', $value);
        if (preg_match('/[^\x20-\x7e]/', $value) !== 1) {
            return $value;
        }

        return mb_encode_mimeheader($value, 'UTF-8', 'Q', "\r\n");
    }
}
