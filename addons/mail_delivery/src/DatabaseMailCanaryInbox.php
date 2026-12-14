<?php

declare(strict_types=1);

namespace Heptapod\Addons\MailDelivery;

use Carbon\CarbonImmutable;
use Heptapod\Contracts\MailCanaryInbox;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class DatabaseMailCanaryInbox implements MailCanaryInbox
{
    /** Evaluations every 5 minutes: a longer silence means the check was off or paused (or the scheduler down), and watching restarts. */
    private const int GapMinutes = 15;

    public function record(string $token, array $mail): void
    {
        DB::transaction(function () use ($token, $mail): void {
            // The parent check first, then its site, as cron pings do: from a site's deletion mark on, a canary answers
            // like an unknown address.
            $checkId = DB::table('mail_delivery_inboxes')->where('token', $token)->value('check_id');
            if (! is_int($checkId)) {
                throw new ModelNotFoundException;
            }
            DB::table('checks')->where('id', $checkId)->lock('FOR KEY SHARE')->first(['id']);
            if (DB::table('checks')->join('sites', 'sites.id', '=', 'checks.site_id')->where('checks.id', $checkId)
                ->whereNotNull('sites.marked_for_deletion_at')->exists()) {
                throw new ModelNotFoundException;
            }
            $arrival = CarbonImmutable::parse($mail['received_at'])->format('Y-m-d H:i:s.uP');
            // One conditional write: only a newer arrival replaces the last mail, so a late or repeated report can
            // neither recover the check nor move its deadline back.
            $updated = DB::table('mail_delivery_inboxes')->where('check_id', $checkId)->where('token', $token)
                ->where(static fn (Builder $query): Builder => $query->whereNull('last_mail_at')->orWhere('last_mail_at', '<', $arrival))
                ->update(['last_mail' => json_encode($mail, JSON_THROW_ON_ERROR), 'last_mail_at' => $arrival]);
            // A rotation between the lookup and the write leaves the old token matching nothing.
            if ($updated === 0 && ! DB::table('mail_delivery_inboxes')->where('token', $token)->exists()) {
                throw new ModelNotFoundException;
            }
        });
    }

    public function rotate(int $checkId): void
    {
        $this->inbox($checkId);
        // The same shape as the column default: 32 lowercase hex characters.
        DB::table('mail_delivery_inboxes')->where('check_id', $checkId)->update(['token' => bin2hex(random_bytes(16))]);
    }

    public function restartWatching(CarbonImmutable $at): void
    {
        $now = $at->format('Y-m-d H:i:s.uP');
        DB::table('mail_delivery_inboxes')->update(['watching_since' => $now, 'evaluated_at' => $now]);
    }

    /** The check's inbox, created with a fresh token on first use. */
    public function inbox(int $checkId): MailDeliveryInbox
    {
        DB::table('mail_delivery_inboxes')->insertOrIgnore(['check_id' => $checkId]);
        $row = DB::table('mail_delivery_inboxes')->where('check_id', $checkId)->first() ?? throw new \LogicException('The inbox was not created.');
        /** @var \stdClass&object{token: string, last_mail: string|null, last_mail_at: string|null, watching_since: string|null} $row */
        /** @var array{received_at: string, sent_at: string|null, from: string|null, message_id: string|null, delay_seconds: int|null, spf: string|null, dkim: string|null, dmarc: string|null, spf_domain?: string|null, dkim_domains?: list<array{domain: string|null, verdict: string}>|null, from_domain?: string|null, dmarc_policy?: string|null}|null $lastMail */
        $lastMail = $row->last_mail === null ? null : json_decode($row->last_mail, true, 4, JSON_THROW_ON_ERROR);

        return new MailDeliveryInbox($row->token, $lastMail, $row->last_mail_at === null ? null : CarbonImmutable::parse($row->last_mail_at),
            $row->watching_since === null ? null : CarbonImmutable::parse($row->watching_since));
    }

    /**
     * Records an evaluation at $at and returns since when the check has been watching: the first evaluation, or the first
     * one after a silence longer than GapMinutes (check or site paused, check turned off, scheduler stopped), so that time
     * never counts as missing mail. A relay or feature coming back restarts watching explicitly (restartWatching), however short.
     * An evaluation older than the recorded one (a revoked run finishing late) moves neither clock back.
     */
    public function watch(int $checkId, CarbonImmutable $at): CarbonImmutable
    {
        $now = $at->format('Y-m-d H:i:s.uP');
        $row = DB::selectOne('UPDATE mail_delivery_inboxes SET watching_since = CASE WHEN evaluated_at IS NULL OR evaluated_at < ?
            THEN ?::timestamptz ELSE watching_since END, evaluated_at = ? WHERE check_id = ? AND (evaluated_at IS NULL OR evaluated_at < ?)
            RETURNING watching_since', [$at->subMinutes(self::GapMinutes)->format('Y-m-d H:i:s.uP'), $now, $now, $checkId, $now])
            ?? DB::selectOne('SELECT watching_since FROM mail_delivery_inboxes WHERE check_id = ?', [$checkId]);
        if (! is_object($row) || ! isset($row->watching_since) || ! is_string($row->watching_since)) {
            throw new \LogicException('Watching needs the inbox.');
        }

        return CarbonImmutable::parse($row->watching_since);
    }
}
