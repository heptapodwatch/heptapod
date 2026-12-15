<?php

declare(strict_types=1);

namespace Heptapod\Addons\Channels;

use Heptapod\Contracts\Mail\EvidenceBlock;
use Heptapod\Contracts\Mail\MailDeliveryMode;
use Heptapod\Contracts\Mail\MailTransportDiagnosis;
use Heptapod\Contracts\Notifications\ChannelRecipient;
use Heptapod\Contracts\Notifications\ChannelType;
use Heptapod\Contracts\Notifications\DeliveryResult;
use Heptapod\Contracts\Notifications\DeliveryState;
use Heptapod\Contracts\Schema\Field;
use Heptapod\Contracts\Schema\FieldPresentation;
use Heptapod\Contracts\Schema\FieldType;
use Heptapod\Contracts\Schema\Schema;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Email;

/**
 * The "heptapod.mail" driver. The Laravel mail driver ignores the route for Mailables (vendor MailChannel),
 * so this driver checks that the Notification addressed exactly the recipient's route before it sends.
 */
final readonly class MailChannel implements ChannelType
{
    public function key(): string
    {
        return 'mail';
    }

    public function nameKey(): string
    {
        return 'notifications.channel.mail';
    }

    public function descriptionKey(): string
    {
        return 'notifications.channel.mail.description';
    }

    public function icon(): string
    {
        return 'mail';
    }

    public function configSchema(): Schema
    {
        return new Schema(['email' => new Field(FieldType::String, ['required', 'email'], presentation: new FieldPresentation('channels.field.email'))]);
    }

    public function supportsIdempotencyKey(): bool
    {
        return false;
    }

    public function send(ChannelRecipient $recipient, Notification $notification): DeliveryResult
    {
        $route = self::route($recipient);
        if ($route instanceof DeliveryResult) {
            return $route;
        }
        if (! method_exists($notification, 'toMail')) {
            throw new \LogicException('A mail notification must render toMail().');
        }
        $mail = $notification->toMail($recipient);
        if (! $mail instanceof Mailable) {
            throw new \LogicException('Notification mail must be a Mailable.');
        }
        // Check the final Symfony message: it carries the recipients from to()/cc()/bcc() and from envelope().
        $mail->withSymfonyMessage(static function (Email $message) use ($route): void {
            $recipients = [...$message->getTo(), ...$message->getCc(), ...$message->getBcc()];
            if (count($recipients) !== 1 || strcasecmp($recipients[0]->getAddress(), $route) !== 0) {
                throw new \LogicException('Notification mail must be addressed to exactly its recipient route.');
            }
        });
        try {
            // Synchronous mail keeps provider acceptance observable.
            // Resolved per send: the driver is a singleton, the mail manager is not.
            $sent = Mail::mailer()->send($mail);
        } catch (TransportExceptionInterface $exception) {
            $diagnosis = MailTransportDiagnosis::describe($exception);
            Log::warning('Notification transport failed.', ['destination_id' => $recipient->destination->destinationId, 'channel' => 'mail', 'diagnosis' => $diagnosis]);

            return new DeliveryResult(DeliveryState::Failed, 'notifications.transport_failed', diagnosis: $diagnosis);
        }

        // A null SentMessage only comes from the mail fake or a MessageSending veto; the app registers no veto listener.
        return new DeliveryResult(MailDeliveryMode::stayedLocal($sent) ? DeliveryState::Logged : DeliveryState::Sent, providerMessageId: $sent?->getMessageId());
    }

    /**
     * The mail the engine renders and sends (engine/crates/notify/src/mail): the final model and branding in their PHP
     * property names (binary as base64), its one recipient, the reply address and the attached files.
     *
     * @return array<string, mixed>|DeliveryResult
     */
    public function enginePayload(ChannelRecipient $recipient, Notification $notification): array|DeliveryResult
    {
        $route = self::route($recipient);
        if ($route instanceof DeliveryResult) {
            return $route;
        }
        if (! method_exists($notification, 'toMail')) {
            throw new \LogicException('A mail notification must render toMail().');
        }
        $mail = $notification->toMail($recipient);
        if (! $mail instanceof TemplateMail) {
            throw new \LogicException('The engine sends template mail only.');
        }
        /** @var list<array{name: string|null, address: string}> $recipients Mailable::setAddress() */
        $recipients = [...$mail->to, ...$mail->cc, ...$mail->bcc];
        if (count($recipients) !== 1 || strcasecmp($recipients[0]['address'], $route) !== 0) {
            throw new \LogicException('Notification mail must be addressed to exactly its recipient route.');
        }
        /** @var list<array{name: string|null, address: string}> $replyTo */
        $replyTo = $mail->replyTo;
        if ($mail->attachments !== [] || $mail->diskAttachments !== [] || count($replyTo) > 1) {
            throw new \LogicException('The engine sends attached data and one reply address only.');
        }
        /** @var list<array{data: string, name: string, options: array{mime?: string}}> $files Mailable::attachData() */
        $files = $mail->rawAttachments;

        return ['transport' => 'mail', 'model' => self::json($mail->model), 'branding' => self::json($mail->branding), 'to' => $recipients[0]['address'],
            'reply_to' => $replyTo === [] ? null : ['address' => $replyTo[0]['address'], 'name' => $replyTo[0]['name'] ?? ''],
            'attachments' => array_map(static fn (array $file): array => ['filename' => $file['name'],
                'mime' => $file['options']['mime'] ?? throw new \LogicException('An attachment needs its MIME type.'), 'bytes' => base64_encode($file['data'])], $files)];
    }

    private static function route(ChannelRecipient $recipient): string|DeliveryResult
    {
        $route = $recipient->routeNotificationFor('mail');
        if (! is_string($route) || $route === '') {
            Log::error('Notification mail has no route.', ['exception' => new \LogicException('Mail recipient has no address.'), 'destination_id' => $recipient->destination->destinationId]);

            return new DeliveryResult(DeliveryState::Failed, 'notifications.no_route', diagnosis: __('notifications.no_route', locale: $recipient->destination->locale));
        }

        return $route;
    }

    /** A mail model value as the engine's serde shape reads it: public properties, enums by value, block types named. */
    private static function json(mixed $value, ?string $key = null): mixed
    {
        return match (true) {
            is_string($value) && in_array($key, ['avatarPng', 'bytes'], true) => base64_encode($value),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof EvidenceBlock => ['type' => $value->type(), ...self::properties($value)],
            is_object($value) => self::properties($value),
            is_array($value) => array_combine(array_keys($value), array_map(self::json(...), $value, array_map(strval(...), array_keys($value)))),
            default => $value,
        };
    }

    /** @return array<mixed> */
    private static function properties(object $value): array
    {
        $properties = [];
        foreach (get_object_vars($value) as $name => $property) {
            $properties[$name] = self::json($property, $name);
        }

        return $properties;
    }
}
