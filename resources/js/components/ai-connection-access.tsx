import { useTranslation } from 'react-i18next';
import { TooltipHint } from '@/components/truncated-text';
import { Badge } from '@/components/ui/badge';

/** What an AI app's connection may do: only read, or also write. Its abilities are in the tooltip, after an optional hint. */
export function AiConnectionAccess({
    abilities,
    hint,
}: {
    abilities: string[];
    hint?: string;
}) {
    const { t } = useTranslation();
    const readOnly = abilities.every((ability) => ability.endsWith(':read'));
    return (
        <TooltipHint
            content={[hint, abilities.join(', ')].filter(Boolean).join(' ')}
        >
            <Badge className="font-normal">
                {t(
                    readOnly
                        ? 'api_tokens.connection.read'
                        : 'api_tokens.connection.write',
                )}
            </Badge>
        </TooltipHint>
    );
}
