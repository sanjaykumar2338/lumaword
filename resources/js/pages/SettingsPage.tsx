import { useEffect, useState, type FormEvent } from 'react';
import { AppShell } from '../components/AppShell';
import { FormField } from '../components/FormField';
import { NotificationHelp } from '../components/NotificationHelp';
import { TestNotificationControl, type TestNotificationStatus } from '../components/TestNotificationControl';
import { TimezoneSelect } from '../components/TimezoneSelect';
import { BillingOverview } from '../components/BillingOverview';
import { useAuth } from '../context/AuthContext';
import { ApiError, apiRequest } from '../lib/api';
import { isSupportedTimezone, resolveReminderTimezone } from '../lib/timezones';
import {
    BrowserPushError,
    disableBrowserPush as unsubscribeBrowserPush,
    enableBrowserPush as subscribeBrowserPush,
    getBrowserPushPermission,
    getCurrentBrowserPushSubscription,
    isBrowserPushAvailable,
} from '../lib/browserPush';
import type { DevotionalReminderPreference, MessageResponse, ResourceResponse, User, YoutubeConnectionStatus } from '../types';

export function SettingsPage() {
    const { user, setUser } = useAuth();
    const [profile, setProfile] = useState({ name: user?.name ?? '', email: user?.email ?? '' });
    const [passwords, setPasswords] = useState({ current_password: '', password: '', password_confirmation: '' });
    const [profileErrors, setProfileErrors] = useState<Record<string, string[]>>({});
    const [passwordErrors, setPasswordErrors] = useState<Record<string, string[]>>({});
    const [reminderErrors, setReminderErrors] = useState<Record<string, string[]>>({});
    const [notice, setNotice] = useState('');
    const [deletionPassword, setDeletionPassword] = useState('');
    const [deletionConfirmation, setDeletionConfirmation] = useState('');
    const [deletionError, setDeletionError] = useState('');
    const [deletingAccount, setDeletingAccount] = useState(false);
    const [youtubeConnection, setYoutubeConnection] = useState<YoutubeConnectionStatus | null>(null);
    const [disconnectingYoutube, setDisconnectingYoutube] = useState(false);
    const [youtubeError, setYoutubeError] = useState('');
    const [reminder, setReminder] = useState<DevotionalReminderPreference | null>(null);
    const [reminderLoading, setReminderLoading] = useState(true);
    const [reminderWorking, setReminderWorking] = useState(false);
    const browserPushAvailable = isBrowserPushAvailable();
    const [browserSubscription, setBrowserSubscription] = useState<PushSubscription | null>(null);
    const [browserNotificationPermission, setBrowserNotificationPermission] = useState<NotificationPermission | null>(null);
    const [browserSubscriptionLoading, setBrowserSubscriptionLoading] = useState(browserPushAvailable);
    const [testNotificationWorking, setTestNotificationWorking] = useState(false);
    const [testNotificationRetryAfter, setTestNotificationRetryAfter] = useState(0);
    const [testNotificationStatus, setTestNotificationStatus] = useState<TestNotificationStatus | null>(null);

    useEffect(() => {
        apiRequest<YoutubeConnectionStatus>('/api/v1/youtube/connection')
            .then(setYoutubeConnection)
            .catch(() => setYoutubeConnection(null));
    }, []);

    useEffect(() => {
        if (testNotificationRetryAfter <= 0) {
            return;
        }

        const timer = window.setInterval(() => {
            setTestNotificationRetryAfter((seconds) => Math.max(0, seconds - 1));
        }, 1000);

        return () => window.clearInterval(timer);
    }, [testNotificationRetryAfter]);

    useEffect(() => {
        apiRequest<ResourceResponse<DevotionalReminderPreference>>('/api/v1/devotional-reminder-preferences')
            .then((response) => setReminder({
                ...response.data,
                timezone: resolveReminderTimezone(
                    response.data.timezone_configured,
                    response.data.timezone,
                    response.data.timezone_options,
                ),
            }))
            .catch(() => setReminderErrors({ enabled: ['Reminder settings could not be loaded. Please refresh and try again.'] }))
            .finally(() => setReminderLoading(false));
    }, []);

    useEffect(() => {
        if (!browserPushAvailable) {
            return;
        }

        let current = true;
        setBrowserNotificationPermission(getBrowserPushPermission());

        getCurrentBrowserPushSubscription()
            .then((subscription) => {
                if (current) setBrowserSubscription(subscription);
            })
            .catch((error) => {
                if (current) setReminderErrors((errors) => ({ ...errors, enabled: [browserPushErrorMessage(error)] }));
            })
            .finally(() => {
                if (current) setBrowserSubscriptionLoading(false);
            });

        return () => {
            current = false;
        };
    }, [browserPushAvailable]);

    const updateProfile = async (event: FormEvent) => {
        event.preventDefault(); setProfileErrors({}); setNotice('');
        try {
            const response = await apiRequest<ResourceResponse<User>>('/api/v1/user/profile', { method: 'PATCH', body: JSON.stringify(profile) });
            setUser(response.data); setNotice(response.message ?? 'Profile updated.');
        } catch (error) {
            setProfileErrors(error instanceof ApiError ? error.errors : { email: ['Unable to update your profile.'] });
        }
    };

    const updatePassword = async (event: FormEvent) => {
        event.preventDefault(); setPasswordErrors({}); setNotice('');
        try {
            const response = await apiRequest<MessageResponse>('/api/v1/user/password', { method: 'PUT', body: JSON.stringify(passwords) });
            setPasswords({ current_password: '', password: '', password_confirmation: '' }); setNotice(response.message);
        } catch (error) {
            setPasswordErrors(error instanceof ApiError ? error.errors : { current_password: ['Unable to update your password.'] });
        }
    };

    const deleteAccount = async (event: FormEvent) => {
        event.preventDefault();
        setDeletionError('');
        setDeletingAccount(true);

        try {
            await apiRequest<MessageResponse>('/api/v1/user', {
                method: 'DELETE',
                body: JSON.stringify({ confirmation: deletionConfirmation, current_password: deletionPassword }),
            });
            window.location.replace('/');
        } catch (error) {
            setDeletionError(error instanceof ApiError ? error.errors.subscription?.[0] ?? error.errors.current_password?.[0] ?? error.message : 'Account deletion failed. Please try again.');
            setDeletingAccount(false);
        }
    };

    const disconnectYoutube = async () => {
        if (!window.confirm('Disconnect YouTube and delete studies created from retrieved YouTube captions?')) return;
        setDisconnectingYoutube(true);
        setYoutubeError('');

        try {
            const response = await apiRequest<MessageResponse>('/api/v1/youtube/connection', { method: 'DELETE' });
            setYoutubeConnection((connection) => connection ? { ...connection, connected: false, channel: null } : null);
            setNotice(response.message);
        } catch (error) {
            setYoutubeError(error instanceof ApiError ? error.message : 'YouTube could not be disconnected. Please try again.');
        } finally {
            setDisconnectingYoutube(false);
        }
    };

    const saveReminder = async (event?: FormEvent, overrides: Partial<DevotionalReminderPreference> = {}) => {
        event?.preventDefault();
        if (!reminder) return;

        const values = { ...reminder, ...overrides };

        if (!isSupportedTimezone(values.timezone, reminder.timezone_options)) {
            setReminderErrors((errors) => ({ ...errors, timezone: ['Select a valid timezone from the list.'] }));
            return;
        }

        setReminderWorking(true); setReminderErrors({}); setNotice(''); setTestNotificationStatus(null);

        try {
            const response = await updateReminderPreference(reminder, overrides);
            setReminder(response.data); setNotice(response.message ?? 'Reminder preferences updated.');
        } catch (error) {
            setReminderErrors(error instanceof ApiError ? error.errors : { enabled: ['Unable to update reminder preferences.'] });
        } finally {
            setReminderWorking(false);
        }
    };

    const enableBrowserPush = async () => {
        if (!reminder || !browserPushAvailable || !reminder.vapid_public_key) return;

        setReminderWorking(true); setReminderErrors({}); setNotice(''); setTestNotificationStatus(null);

        try {
            const subscription = await subscribeBrowserPush(reminder.vapid_public_key, async (payload) => {
                await apiRequest('/api/v1/push-subscriptions', {
                    method: 'POST',
                    body: JSON.stringify(payload),
                });
            });
            setBrowserSubscription(subscription);
            const response = await updateReminderPreference(reminder, { enabled: true });
            setReminder(response.data);
            setNotice('Browser notifications are enabled.');
        } catch (error) {
            getCurrentBrowserPushSubscription()
                .then((subscription) => setBrowserSubscription(subscription))
                .catch(() => undefined);
            setReminderErrors({ enabled: [browserPushErrorMessage(error, 'Browser notifications could not be enabled. Please try again.')] });
        } finally {
            setReminderWorking(false);
        }
    };

    const disableBrowserPush = async () => {
        if (!reminder || !browserSubscription) return;

        setReminderWorking(true); setReminderErrors({}); setNotice(''); setTestNotificationStatus(null);

        try {
            await unsubscribeBrowserPush(browserSubscription, async (endpoint) => {
                await apiRequest('/api/v1/push-subscriptions', {
                    method: 'DELETE',
                    body: JSON.stringify({ endpoint }),
                });
            });
            setBrowserSubscription(null);
            const response = await updateReminderPreference(reminder, { enabled: false });
            setReminder(response.data);
            setNotice('Devotional reminders and this browser’s notifications are disabled.');
        } catch (error) {
            getCurrentBrowserPushSubscription()
                .then((subscription) => setBrowserSubscription(subscription))
                .catch(() => undefined);
            setReminderErrors({ enabled: [browserPushErrorMessage(error, 'Browser notifications could not be disabled. Please try again.')] });
        } finally {
            setReminderWorking(false);
        }
    };

    const sendTestNotification = async () => {
        if (!browserSubscription) return;

        setTestNotificationWorking(true); setTestNotificationStatus(null);

        try {
            const permission = getBrowserPushPermission();
            setBrowserNotificationPermission(permission);

            if (permission !== 'granted') {
                throw new BrowserPushError('Chrome notification permission is not granted. Allow notifications for Luma in Chrome and try again.');
            }

            const response = await apiRequest<{
                message: string;
                delivery_status: 'accepted_by_push_service';
                display_status: 'not_confirmed';
            }>('/api/v1/push-subscriptions/test', {
                method: 'POST',
                body: JSON.stringify({ endpoint: browserSubscription.endpoint }),
            });
            setTestNotificationStatus({
                type: 'success',
                message: response.delivery_status === 'accepted_by_push_service'
                    ? 'Test notification was accepted by the push service. Chrome and Windows must still be allowed to display it.'
                    : 'The test notification could not be confirmed for delivery. Please try again.',
            });
        } catch (error) {
            if (error instanceof ApiError && error.status === 429) {
                setTestNotificationRetryAfter(error.retryAfter ?? 0);
            }

            if (error instanceof ApiError && error.status === 410) {
                try {
                    await browserSubscription.unsubscribe();
                } catch {
                    // The server has already removed the expired subscription.
                }

                setBrowserSubscription(null);
            }

            setTestNotificationStatus({
                type: 'error',
                message: error instanceof ApiError ? error.message : 'The test notification could not be sent. Please try again.',
            });
        } finally {
            setTestNotificationWorking(false);
        }
    };

    return (
        <AppShell>
            <header className="border-b border-black/10 pb-8"><p className="text-xs font-bold uppercase tracking-[0.22em] text-moss">Account</p><h1 className="mt-2 text-4xl font-semibold tracking-[-0.055em] sm:text-5xl">Settings</h1><p className="mt-3 text-sm text-stone-600">Manage your account and devotional rhythm.</p></header>
            {notice && <div role="status" className="mt-6 rounded-xl border border-lime-700/20 bg-lime-100 px-4 py-3 text-sm font-medium text-moss">{notice}</div>}
            <div className="mt-8 grid gap-6 xl:grid-cols-2">
                <section className="rounded-2xl border border-black/10 bg-paper p-6 sm:p-8"><h2 className="text-xl font-semibold">Profile</h2><p className="mt-2 text-sm text-stone-600">Your name and sign-in email.</p><form onSubmit={updateProfile} className="mt-7 grid gap-5"><FormField id="settings-name" label="Name" value={profile.name} onChange={(event) => setProfile((value) => ({ ...value, name: event.target.value }))} error={profileErrors.name?.[0]} required /><FormField id="settings-email" label="Email address" type="email" value={profile.email} onChange={(event) => setProfile((value) => ({ ...value, email: event.target.value }))} error={profileErrors.email?.[0]} required /><button className="h-11 justify-self-start rounded-xl bg-ink px-5 text-sm font-semibold text-white hover:bg-moss">Save profile</button></form></section>
                <section className="rounded-2xl border border-black/10 bg-paper p-6 sm:p-8"><h2 className="text-xl font-semibold">Password</h2><p className="mt-2 text-sm text-stone-600">Confirm your current password before choosing a new one.</p><form onSubmit={updatePassword} className="mt-7 grid gap-5"><FormField id="current-password" label="Current password" type="password" autoComplete="current-password" value={passwords.current_password} onChange={(event) => setPasswords((value) => ({ ...value, current_password: event.target.value }))} error={passwordErrors.current_password?.[0]} required /><FormField id="new-password" label="New password" type="password" autoComplete="new-password" value={passwords.password} onChange={(event) => setPasswords((value) => ({ ...value, password: event.target.value }))} error={passwordErrors.password?.[0]} required /><FormField id="confirm-password" label="Confirm new password" type="password" autoComplete="new-password" value={passwords.password_confirmation} onChange={(event) => setPasswords((value) => ({ ...value, password_confirmation: event.target.value }))} required /><button className="h-11 justify-self-start rounded-xl bg-ink px-5 text-sm font-semibold text-white hover:bg-moss">Update password</button></form></section>
            </div>

            <section className="mt-6 rounded-[1.75rem] border border-black/10 bg-paper p-6 sm:p-8" aria-labelledby="membership-title"><div id="membership-title"><BillingOverview compact /></div></section>
            <section className="mt-6 rounded-[1.75rem] border border-black/10 bg-paper p-6 sm:p-8" aria-labelledby="youtube-title">
                <h2 id="youtube-title" className="text-2xl font-semibold">YouTube connection</h2>
                <p className="mt-2 text-sm text-stone-600">{youtubeConnection?.connected ? `${youtubeConnection.channel?.title ?? 'Your channel'} is connected.` : 'No YouTube channel is connected.'}</p>
                {youtubeConnection?.connected && <><p className="mt-3 max-w-2xl text-sm leading-6 text-stone-600">Disconnecting revokes LUMA's Google access and deletes LUMA studies created from retrieved YouTube captions, including generated notes. It does not delete anything on YouTube.</p><button type="button" disabled={disconnectingYoutube} onClick={disconnectYoutube} className="mt-4 rounded-xl border border-red-300 px-5 py-2.5 text-sm font-semibold text-red-700 hover:bg-red-50 disabled:opacity-50">{disconnectingYoutube ? 'Disconnecting…' : 'Disconnect YouTube'}</button></>}
                {youtubeError && <p role="alert" className="mt-3 text-sm text-red-700">{youtubeError}</p>}
            </section>
            <section className="mt-6 rounded-[1.75rem] border border-black/10 bg-paper p-6 sm:p-8" aria-labelledby="reminders-title">
                <p className="text-xs font-bold uppercase tracking-[0.22em] text-moss">Devotional rhythm</p><h2 id="reminders-title" className="mt-2 text-2xl font-semibold">Daily reminders</h2><p className="mt-2 max-w-2xl text-sm leading-6 text-stone-600">Receive one respectful reminder at your local time if you have not completed a devotional that day. Browser permission is requested only when you choose to enable it.</p>
                {reminderErrors.enabled?.[0] && <p role="alert" className="mt-4 rounded-xl bg-red-50 px-4 py-3 text-sm text-red-800">{reminderErrors.enabled[0]}</p>}
                {reminderLoading ? <p className="mt-6 text-sm text-stone-500">Loading reminder settings…</p> : reminder && <form onSubmit={(event) => saveReminder(event)} className="mt-6 grid gap-5 sm:grid-cols-2">
                    <label className="grid gap-2 text-sm font-semibold">Reminder time<input type="time" required value={reminder.reminder_time} onChange={(event) => setReminder({ ...reminder, reminder_time: event.target.value })} className="h-11 rounded-xl border border-stone-300 bg-white px-3 font-normal outline-none focus:border-moss" />{reminderErrors.reminder_time?.[0] && <span className="text-xs text-red-700">{reminderErrors.reminder_time[0]}</span>}</label>
                    <TimezoneSelect id="settings-timezone" label="Timezone" value={reminder.timezone} options={reminder.timezone_options} onChange={(timezone) => setReminder({ ...reminder, timezone })} error={reminderErrors.timezone?.[0]} />
                    <label className="flex items-center gap-3 text-sm font-semibold sm:col-span-2"><input type="checkbox" checked={reminder.enabled} onChange={(event) => setReminder({ ...reminder, enabled: event.target.checked })} className="size-5 accent-moss" />Send daily devotional reminders</label>
                    <div className="flex flex-wrap gap-3 sm:col-span-2"><button disabled={reminderWorking || testNotificationWorking} className="h-11 rounded-xl bg-ink px-5 text-sm font-semibold text-white hover:bg-moss disabled:opacity-60">Save reminder settings</button>{browserSubscriptionLoading ? <button type="button" disabled className="h-11 rounded-xl bg-acid px-5 text-sm font-bold text-ink disabled:cursor-not-allowed disabled:opacity-50">Checking browser notifications…</button> : browserSubscription ? <button type="button" disabled={reminderWorking || testNotificationWorking} onClick={disableBrowserPush} className="h-11 rounded-xl border border-red-300 px-5 text-sm font-semibold text-red-700 hover:bg-red-50 disabled:opacity-60">Disable browser notifications</button> : <button type="button" disabled={reminderWorking || !browserPushAvailable || !reminder.push_supported} onClick={enableBrowserPush} className="h-11 rounded-xl bg-acid px-5 text-sm font-bold text-ink hover:bg-lime-300 disabled:cursor-not-allowed disabled:opacity-50">Enable browser notifications</button>}<TestNotificationControl active={browserSubscription !== null} disabled={reminderWorking} sending={testNotificationWorking} retryAfter={testNotificationRetryAfter} status={testNotificationStatus} onSend={sendTestNotification} /></div>
                    <div className="sm:col-span-2"><NotificationHelp /></div>
                    {browserNotificationPermission && browserNotificationPermission !== 'granted' && <p role="alert" className="text-xs text-amber-800 sm:col-span-2">Chrome permission is currently {browserNotificationPermission}. Allow notifications for Luma before sending a test.</p>}
                    {!browserPushAvailable && <p className="text-xs text-stone-500 sm:col-span-2">This browser does not expose the Web Push APIs Luma needs.</p>}
                    {browserPushAvailable && !reminder.push_supported && <p className="text-xs text-amber-800 sm:col-span-2">Web Push keys must be configured on the server before notifications can be enabled.</p>}
                    <p className="text-xs leading-5 text-stone-500 sm:col-span-2">Web Push works in supported desktop and mobile browsers over HTTPS. This does not enable native iOS app notifications.</p>
                </form>}
            </section>
            <section className="mt-6 rounded-[1.75rem] border border-red-300 bg-paper p-6 sm:p-8" aria-labelledby="delete-account-title">
                <h2 id="delete-account-title" className="text-2xl font-semibold">Delete your account</h2>
                <p className="mt-3 max-w-2xl text-sm leading-6 text-stone-600">This permanently removes your LUMA account and saved study content. Cancel an active web membership through Manage billing first. Apple App Store or Google Play subscriptions must be cancelled in the store separately. Read the <a href="/account-deletion" className="font-semibold underline underline-offset-2">account deletion details</a> before continuing.</p>
                <form onSubmit={deleteAccount} className="mt-6 grid max-w-md gap-4">
                    <label className="grid gap-2 text-sm font-semibold">Current password<input type="password" autoComplete="current-password" required value={deletionPassword} onChange={(event) => setDeletionPassword(event.target.value)} className="h-11 rounded-xl border border-stone-300 bg-white px-3 font-normal" /></label>
                    <label className="grid gap-2 text-sm font-semibold">Type DELETE to confirm<input type="text" required pattern="DELETE" value={deletionConfirmation} onChange={(event) => setDeletionConfirmation(event.target.value)} className="h-11 rounded-xl border border-stone-300 bg-white px-3 font-normal" /></label>
                    {deletionError && <p role="alert" className="text-sm text-red-700">{deletionError}</p>}
                    <button type="submit" disabled={deletingAccount || deletionConfirmation !== 'DELETE'} className="h-11 justify-self-start rounded-xl bg-red-700 px-5 text-sm font-semibold text-white hover:bg-red-800 disabled:opacity-50">{deletingAccount ? 'Deleting account…' : 'Permanently delete account'}</button>
                </form>
            </section>
        </AppShell>
    );
}

async function updateReminderPreference(
    reminder: DevotionalReminderPreference,
    overrides: Partial<DevotionalReminderPreference>,
): Promise<ResourceResponse<DevotionalReminderPreference>> {
    const values = { ...reminder, ...overrides };

    return apiRequest<ResourceResponse<DevotionalReminderPreference>>('/api/v1/devotional-reminder-preferences', {
        method: 'PUT',
        body: JSON.stringify({
            enabled: values.enabled,
            reminder_time: values.reminder_time,
            timezone: values.timezone,
        }),
    });
}

function browserPushErrorMessage(error: unknown, fallback = 'Browser notifications are unavailable. Please try again.'): string {
    if (error instanceof BrowserPushError || error instanceof ApiError) {
        return error.message;
    }

    return fallback;
}
