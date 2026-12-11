import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';

/** A setting edited in a sheet: its value as one sentence, and Change… for someone who may change it. */
export function SettingSummary({
    children,
    onChange,
}: {
    children: ReactNode;
    /** Opens the setting's sheet; without it the sentence stands alone. */
    onChange?: () => void;
}) {
    const { t } = useTranslation();
    return (
        <div
            data-setting-summary
            className="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-4"
        >
            <div className="min-w-0 flex-1 basis-64 text-sm">{children}</div>
            {onChange && (
                <Button type="button" variant="outline" onClick={onChange}>
                    {t('Change…')}
                </Button>
            )}
        </div>
    );
}
