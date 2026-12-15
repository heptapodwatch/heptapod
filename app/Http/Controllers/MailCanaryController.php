<?php

declare(strict_types=1);

namespace Heptapod\Http\Controllers;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\MailCanaryInbox;
use Heptapod\Contracts\MailCanaryReport;
use Heptapod\Exceptions\ExpectedRefusal;
use Heptapod\Settings\CanaryMailRelaySecret;
use Heptapod\Settings\InstanceSettings;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * POST /mail/canary: the mail relay reports one received canary as JSON for a mail delivery check. The relay
 * reads the mail and vouches for the envelope recipient and the receiving side's verdicts; Heptapod parses no mail.
 */
final class MailCanaryController
{
    /** The web server refuses larger bodies before PHP (request_body in the Caddyfiles); this bounded read is the second line. */
    private const int MaxBodyBytes = 8 * 1024;

    /** One relay posts every canary of the instance: at most this many per minute after authentication. */
    private const int CanariesPerMinute = 600;

    /** How far the relay's clock may run ahead of ours. */
    private const int ClockSkewMinutes = 5;

    private const string Verdict = 'in:pass,fail,softfail,neutral,none,temperror,permerror';

    /** A lowercase domain name of at least two DNS labels (A-labels: letters, digits, hyphens), at most 253 characters; never an address. */
    private const string Domain = 'regex:/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D';

    /** The domain keys came after the first relay version: a relay sends all of them or none. */
    private const string DomainKeys = 'present_with:canary.spf_domain,canary.dkim_domains,canary.from_domain,canary.dmarc_policy';

    /** ISO 8601 as JavaScript's toISOString() writes it (milliseconds), with microseconds or an offset; never a phrase such as "tomorrow". */
    private const string Instant = 'date_format:Y-m-d\\TH:i:s.vp,Y-m-d\\TH:i:s.up,Y-m-d\\TH:i:sP';

    public function __invoke(Request $request, InstanceSettings $settings, CanaryMailRelaySecret $relay): Response
    {
        $address = $settings->canary_mail_address;
        $secret = $relay->current();
        // The route's feature:mail_delivery gate answers while the feature or its addon is off; this is the same answer.
        if ($address === null || $secret === null) {
            throw $this->notFound($request);
        }
        abort_unless(hash_equals($secret, (string) $request->bearerToken()), 401);
        abort_unless($request->isJson(), 415);
        // After authentication and keyed by the current secret: a wrong secret uses none of the relay's budget, and a
        // replaced secret starts with a fresh one.
        $bucket = 'cron-mail:'.hash('sha256', $secret);
        if (RateLimiter::hit($bucket, 60) > self::CanariesPerMinute) {
            throw new ExpectedRefusal(429, 'errors.mail_canary.too_many', retryAfterSeconds: max(1, RateLimiter::availableIn($bucket)));
        }
        $body = stream_get_contents($request->getContent(true), self::MaxBodyBytes + 1);
        if ($body === false || strlen($body) > self::MaxBodyBytes) {
            throw new ExpectedRefusal(413, 'errors.mail_canary.too_large', errorCode: 'mail_canary_too_large');
        }
        try {
            $decoded = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = null;
        }
        // Laravel runs only implicit rules on blank strings, so a blank value would pass the enum and date rules: the
        // contract has null for "no value", never "".
        $blank = false;
        if (is_array($decoded)) {
            array_walk_recursive($decoded, static function (mixed $value) use (&$blank): void {
                $blank = $blank || (is_string($value) && trim($value) === '');
            });
        }
        // Associative decoding reads a JSON object such as {} as a PHP list: the signatures must be a JSON array.
        $object = json_decode($body, false, 4);
        if ($blank || (is_object($object) && property_exists($object, 'dkim_domains') && ! is_array($object->dkim_domains))) {
            throw new ExpectedRefusal(422, 'errors.mail_canary.invalid', errorCode: 'mail_canary_invalid');
        }
        // Wrapped, so an unknown top-level key fails the array rule.
        $validator = Validator::make(['canary' => $decoded], [
            'canary' => ['required', 'array:recipient,received_at,from,date,message_id,spf,dkim,dmarc,spf_domain,dkim_domains,from_domain,dmarc_policy'],
            'canary.recipient' => ['required', 'string', 'max:320'],
            'canary.received_at' => ['required', 'string', self::Instant],
            'canary.from' => ['present', 'nullable', 'string', 'max:320'],
            'canary.date' => ['present', 'nullable', 'string', self::Instant],
            'canary.message_id' => ['present', 'nullable', 'string', 'max:998'],
            'canary.spf' => ['present', 'nullable', self::Verdict],
            'canary.dkim' => ['present', 'nullable', self::Verdict],
            'canary.dmarc' => ['present', 'nullable', self::Verdict],
            'canary.spf_domain' => [self::DomainKeys, 'nullable', 'string', self::Domain],
            'canary.dkim_domains' => [self::DomainKeys, 'list', 'max:10'],
            'canary.dkim_domains.*' => ['array:domain,verdict'],
            'canary.dkim_domains.*.domain' => ['present', 'nullable', 'string', self::Domain],
            'canary.dkim_domains.*.verdict' => ['required', self::Verdict],
            'canary.from_domain' => [self::DomainKeys, 'nullable', 'string', self::Domain],
            'canary.dmarc_policy' => [self::DomainKeys, 'nullable', 'in:none,quarantine,reject'],
        ]);
        if ($validator->fails()) {
            throw new ExpectedRefusal(422, 'errors.mail_canary.invalid', errorCode: 'mail_canary_invalid');
        }
        /** @var array{recipient: string, received_at: string, from: string|null, date: string|null, message_id: string|null, spf: string|null, dkim: string|null, dmarc: string|null, spf_domain?: string|null, dkim_domains?: list<array{domain: string|null, verdict: string}>, from_domain?: string|null, dmarc_policy?: string|null} $canary */
        $canary = $validator->validated()['canary'];
        [$local, $domain] = explode('@', $address, 2);
        if (preg_match('/^'.preg_quote($local, '/').'\+([0-9a-f]{32})@'.preg_quote($domain, '/').'$/Di', $canary['recipient'], $token) !== 1) {
            throw $this->notFound($request);
        }
        $receivedAt = CarbonImmutable::parse($canary['received_at'])->utc();
        // The arrival orders reports and sets the deadline; one from the future would hold the check OK until then.
        if ($receivedAt->greaterThan(CarbonImmutable::now()->addMinutes(self::ClockSkewMinutes))) {
            throw new ExpectedRefusal(422, 'errors.mail_canary.invalid', errorCode: 'mail_canary_invalid');
        }
        $sentAt = $canary['date'] === null ? null : CarbonImmutable::parse($canary['date'])->utc();
        try {
            app(MailCanaryInbox::class)->record(strtolower($token[1]), new MailCanaryReport(
                received_at: $receivedAt->format('Y-m-d\TH:i:s.uP'), sent_at: $sentAt?->toIso8601String(),
                from: $canary['from'], message_id: $canary['message_id'],
                // A sender clock ahead of the relay's would otherwise read as a negative delay.
                delay_seconds: $sentAt instanceof CarbonImmutable ? max(0, (int) $sentAt->diffInSeconds($receivedAt, false)) : null,
                spf: $canary['spf'], dkim: $canary['dkim'], dmarc: $canary['dmarc'],
                // A relay without the domain keys (the first relay version) leaves them null.
                spf_domain: $canary['spf_domain'] ?? null, dkim_domains: $canary['dkim_domains'] ?? null,
                from_domain: $canary['from_domain'] ?? null, dmarc_policy: $canary['dmarc_policy'] ?? null,
            ));
        } catch (ModelNotFoundException) {
            throw $this->notFound($request);
        }

        return response()->noContent(headers: ['Cache-Control' => 'no-store, private']);
    }

    /** An unknown or foreign address answers like the switched-off feature: the router's own 404, naming no model. */
    private function notFound(Request $request): NotFoundHttpException
    {
        return new NotFoundHttpException(sprintf('The route %s could not be found.', $request->path()));
    }
}
