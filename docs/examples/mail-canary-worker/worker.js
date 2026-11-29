// Cloudflare Email Worker: reports each mail sent to the canary address to Heptapod as one small JSON object.
// The worker reads the mail; Heptapod never receives the mail itself.
import {
    authentication,
    firstField,
    readHeaderBlock,
} from './authentication-results.js';

export default {
    async email(message, env) {
        const endpoint = new URL(env.HEPTAPOD_CANARY_URL);
        if (endpoint.protocol !== 'https:') {
            throw new Error('HEPTAPOD_CANARY_URL must use https.');
        }
        // The raw header block, read as sent: message.headers joins repeated fields and hides which came first.
        const block = await readHeaderBlock(message.raw);
        const report = {
            // The SMTP envelope recipient, such as canary+<token>@example.com: it names the task.
            recipient: message.to,
            received_at: new Date().toISOString(),
            from: message.from ? message.from.slice(0, 320) : null,
            date: isoDate(firstField(block, 'date')),
            message_id:
                firstField(block, 'message-id')?.trim().slice(0, 998) || null,
            ...authentication(block),
        };
        const response = await fetch(endpoint, {
            method: 'POST',
            // Never follow a redirect: it could carry the secret to another origin.
            redirect: 'manual',
            headers: {
                Authorization: `Bearer ${env.HEPTAPOD_SECRET}`,
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify(report),
        });
        if (response.status !== 204) {
            message.setReject(
                `Heptapod refused the canary report (HTTP ${response.status}).`,
            );
        }
    },
};

function isoDate(value) {
    const date = value?.trim() ? new Date(value.trim()) : null;
    return date && !Number.isNaN(date.getTime()) ? date.toISOString() : null;
}
