import { ViewerTimezoneProvider } from '@/hooks/use-viewer-timezone';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import SettingsLayout from '@/layouts/settings/layout';
import SystemLayout from '@/layouts/system/layout';

/** The layouts of a page that names none of its own; ViewerTimezoneProvider is always the root. */
export function pageLayouts(name: string) {
    switch (true) {
        case name.startsWith('auth/'):
            return [ViewerTimezoneProvider, AuthLayout];
        case name.startsWith('system/'):
            return [ViewerTimezoneProvider, AppLayout, SystemLayout];
        case name.startsWith('settings/'):
            return [ViewerTimezoneProvider, AppLayout, SettingsLayout];
        default:
            return [ViewerTimezoneProvider, AppLayout];
    }
}
