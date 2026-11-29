import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { CopyButton } from '@/components/copy-button';
import { SegmentedControl } from '@/components/segmented-control';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

/** Read-only setup snippets for the client app, with the check's canary address filled in. */
export default function MailDeliverySnippets({
    address,
    onClose,
}: {
    address: string;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const [platform, setPlatform] = useState<'laravel' | 'wordpress'>(
        'laravel',
    );
    const snippet =
        platform === 'laravel'
            ? laravelCanarySnippet(address)
            : wordpressCanarySnippet(address);
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{t('mail_delivery.setup_title')}</DialogTitle>
                    <DialogDescription>
                        {t('mail_delivery.setup_description')}
                    </DialogDescription>
                </DialogHeader>
                <div className="min-w-0 space-y-3">
                    <SegmentedControl
                        label={t('mail_delivery.platform')}
                        value={platform}
                        onValueChange={(value) =>
                            setPlatform(value as 'laravel' | 'wordpress')
                        }
                        options={[
                            { value: 'laravel', label: 'Laravel' },
                            { value: 'wordpress', label: 'WordPress' },
                        ]}
                    />
                    <pre className="max-h-80 overflow-auto rounded-md border bg-muted p-3 font-mono text-xs whitespace-pre">
                        {snippet}
                    </pre>
                    <CopyButton value={snippet} />
                </div>
            </DialogContent>
        </Dialog>
    );
}

function laravelCanarySnippet(address: string): string {
    return `<?php
// app/Mail/HeptapodCanary.php
namespace App\\Mail;

use Illuminate\\Mail\\Mailable;
use Illuminate\\Mail\\Mailables\\Content;
use Illuminate\\Mail\\Mailables\\Envelope;

class HeptapodCanary extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Heptapod mail canary');
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>Heptapod mail canary</p>');
    }
}

// routes/console.php
use App\\Mail\\HeptapodCanary;
use Illuminate\\Support\\Facades\\Mail;
use Illuminate\\Support\\Facades\\Schedule;

// queue() sends through your queue worker like your other mail; use send() if your app sends without a queue.
Schedule::call(fn () => Mail::to('${address}')->queue(new HeptapodCanary))
    ->daily()->name('heptapod-mail-canary');
`;
}

function wordpressCanarySnippet(address: string): string {
    return `<?php
// wp-content/mu-plugins/heptapod-mail-canary.php
add_action('heptapod_mail_canary', function () {
    wp_mail('${address}', 'Heptapod mail canary', 'Heptapod mail canary');
});

add_action('init', function () {
    if (! wp_next_scheduled('heptapod_mail_canary')) {
        wp_schedule_event(time(), 'daily', 'heptapod_mail_canary');
    }
});
`;
}
