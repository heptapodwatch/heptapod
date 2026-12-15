import { cn } from '@/lib/utils';

/** A rendered email as the server built it: its subject, then its HTML in a sandboxed frame. `className` sizes the frame. */
export function EmailPreview({
    subject,
    html,
    title,
    className,
}: {
    subject: string;
    html: string;
    title: string;
    className: string;
}) {
    return (
        <>
            <p className="text-sm font-medium break-words">{subject}</p>
            <iframe
                sandbox=""
                srcDoc={html}
                title={title}
                className={cn('w-full rounded-lg border bg-white', className)}
            />
        </>
    );
}
