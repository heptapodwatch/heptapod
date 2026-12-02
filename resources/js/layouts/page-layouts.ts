import { ViewerTimezoneProvider } from '@/hooks/use-viewer-timezone';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import SettingsLayout from '@/layouts/settings/layout';

/** The layouts of a page that names none of its own; ViewerTimezoneProvider is always the root. */
export function pageLayouts(name: string) {
    switch (true) {
        case name.startsWith('auth/'):
            return [ViewerTimezoneProvider, AuthLayout];
        // System health and Updates & backups are Operations destinations, not settings.
        case name === 'settings/system' || name === 'settings/updates':
            return [ViewerTimezoneProvider, AppLayout];
        case name.startsWith('settings/'):
            return [ViewerTimezoneProvider, AppLayout, SettingsLayout];
        default:
            return [ViewerTimezoneProvider, AppLayout];
    }
}
