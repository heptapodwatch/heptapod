import { TooltipHint } from '@/components/truncated-text';
import { useTranslation } from 'react-i18next';
import { TriangleAlert } from 'lucide-react';
import { useFormat } from '@/hooks/use-format';
import { useStreamState } from '@/hooks/use-live';

export function StreamLostStrip() {
    const { t } = useTranslation();
    const format = useFormat();
    const status = useStreamState('status');
    const dataFrom = useStreamState('dataFrom');
    const dataReloadFailed = useStreamState('dataReloadFailed');
    if (status !== 'lost' && !dataReloadFailed) return null;

    return (
        <div
            role="status"
            className="flex h-8 shrink-0 items-center gap-2 border-b border-status-warn/25 bg-status-warn/8 px-4 text-xs text-status-warn md:px-6"
        >
            <TriangleAlert className="size-4 shrink-0" />
            <TooltipHint content={format.exact(dataFrom)}>
                <span className="font-mono tabular-nums">
                    {t('Reconnecting · showing data from {{time}}', {
                        time: format.time(dataFrom),
                    })}
                </span>
            </TooltipHint>
        </div>
    );
}
