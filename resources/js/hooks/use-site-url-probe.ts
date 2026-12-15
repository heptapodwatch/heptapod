import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
    httpErrorMessage,
    httpErrorStatus,
    HttpValidationError,
    useHttpRequest,
} from '@/hooks/use-http-request';
import { probe as sitesProbe } from '@/routes/sites';

export function useSiteUrlProbe(url: string, auto: boolean, siteId?: number) {
    const { t } = useTranslation();
    const [probe, setProbe] = useState<Heptapod.Data.Ui.SiteProbeData | null>(
        null,
    );
    const [probeState, setProbeState] = useState<
        'idle' | 'loading' | 'done' | 'error'
    >('idle');
    const [probeError, setProbeError] = useState<string | null>(null);
    // The server refused the address itself (422), as opposed to a probe that could not run.
    const [addressInvalid, setAddressInvalid] = useState(false);
    const {
        submit: submitProbe,
        transform: transformProbe,
        cancel: cancelProbe,
    } = useHttpRequest<
        { url: string; site_id?: number },
        Heptapod.Data.Ui.SiteProbeData
    >();
    // Marks a probe as superseded; cancelling the request alone would not reach a response already on its way.
    const abort = useRef<AbortController | null>(null);
    const timer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
    const clearProbe = useCallback(() => {
        clearTimeout(timer.current);
        abort.current?.abort();
        cancelProbe();
        setProbe(null);
        setProbeError(null);
        setAddressInvalid(false);
        setProbeState('idle');
    }, [cancelProbe]);
    const runProbe = useCallback(
        async (force = false) => {
            clearTimeout(timer.current);
            if (probe && !force) return probe;
            abort.current?.abort();
            cancelProbe();
            if (!url.trim()) {
                clearProbe();
                return null;
            }
            const controller = new AbortController();
            abort.current = controller;
            setProbe(null);
            setProbeError(null);
            setAddressInvalid(false);
            setProbeState('loading');
            try {
                transformProbe(() => ({
                    url,
                    ...(siteId ? { site_id: siteId } : {}),
                }));
                const result = await submitProbe(sitesProbe());
                if (controller.signal.aborted) return null;
                setProbe(result);
                setProbeState(result.failure ? 'error' : 'done');
                return result;
            } catch (error) {
                if (!controller.signal.aborted) {
                    setProbeError(
                        error instanceof HttpValidationError &&
                            typeof error.errors.url === 'string'
                            ? error.errors.url
                            : httpErrorMessage(
                                  error,
                                  t,
                                  'sites.url_probe_failed',
                              ),
                    );
                    setAddressInvalid(
                        error instanceof HttpValidationError ||
                            httpErrorStatus(error) === 422,
                    );
                    setProbeState('error');
                }
                return null;
            }
        },
        [
            url,
            siteId,
            clearProbe,
            t,
            probe,
            submitProbe,
            transformProbe,
            cancelProbe,
        ],
    );
    useEffect(() => {
        if (!auto || !url.trim() || probe?.normalised_url === url) return;
        timer.current = setTimeout(() => void runProbe(), 600);
        return () => clearTimeout(timer.current);
    }, [url, auto, runProbe]);
    useEffect(
        () => () => {
            abort.current?.abort();
            cancelProbe();
        },
        [url, cancelProbe],
    );

    return {
        probe,
        probeState,
        probeError,
        addressInvalid,
        runProbe,
        clearProbe,
    };
}
