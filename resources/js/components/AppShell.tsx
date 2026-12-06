import { useState, type ReactNode } from 'react';
import { Link, NavLink } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';
import { Brand } from './Brand';

const navItems = [
    { to: '/dashboard', label: 'Home', icon: 'H' },
    { to: '/sermons/new', label: 'Add sermon', icon: '+' },
    { to: '/sermons', label: 'Sermon library', icon: 'S' },
    { to: '/devotionals', label: 'Devotionals', icon: 'D' },
    { to: '/reading-plans', label: 'Reading plans', icon: 'R' },
    { to: '/bible', label: 'Bible', icon: 'B' },
    { to: '/bible-studies', label: 'Bible study', icon: 'B' },
    { to: '/pricing', label: 'Membership', icon: '$' },
    { to: '/settings', label: 'Account', icon: 'A' },
    { to: '/feedback', label: 'Beta feedback', icon: '?' },
];

export function AppShell({ children }: { children: ReactNode }) {
    const [menuOpen, setMenuOpen] = useState(false);
    const { user, logout } = useAuth();
    const visibleNavItems = user?.is_admin
        ? [...navItems, { to: '/admin', label: 'Admin dashboard', icon: '!' }]
        : navItems;

    const handleLogout = async () => {
        await logout();
        window.location.replace('/');
    };

    return (
        <div className="min-h-screen bg-[#efede4]">
            <aside className="fixed inset-y-0 left-0 z-40 hidden w-64 flex-col overflow-y-auto bg-ink px-5 py-6 text-white lg:flex">
                <Brand inverse />
                <button type="button" onClick={handleLogout} className="mt-6 rounded-xl border border-white/20 px-4 py-3 text-left text-sm font-semibold text-white transition hover:border-acid hover:text-acid">Sign out</button>
                <nav className="mt-8 grid gap-2" aria-label="Dashboard navigation">
                    {visibleNavItems.map((item) => (
                        <NavLink
                            key={item.to}
                            to={item.to}
                            end={item.to === '/sermons' || item.to === '/devotionals' || item.to === '/reading-plans' || item.to === '/bible-studies'}
                            className={({ isActive }) => `flex items-center gap-3 rounded-xl px-4 py-3 text-sm font-medium transition ${isActive ? 'bg-acid text-ink' : 'text-stone-400 hover:bg-white/5 hover:text-white'}`}
                        >
                            <span className="grid size-6 place-items-center rounded-md border border-current/20 text-xs font-bold" aria-hidden="true">{item.icon}</span>
                            {item.label}
                        </NavLink>
                    ))}
                </nav>
                <div className="mt-auto border-t border-white/10 pt-5">
                    <p className="truncate text-sm font-medium">{user?.name}</p>
                    <p className="truncate text-xs text-stone-500">{user?.email}</p>
                </div>
            </aside>

            <header className="sticky top-0 z-30 flex min-h-16 items-center justify-between gap-2 border-b border-black/10 bg-paper/95 px-3 py-3 backdrop-blur sm:px-5 lg:hidden">
                <Brand />
                <div className="flex items-center gap-2">
                    <button type="button" onClick={handleLogout} className="rounded-full border border-stone-300 px-3 py-2 text-xs font-semibold text-ink">Sign out</button>
                    <button
                        type="button"
                        onClick={() => setMenuOpen((open) => !open)}
                        aria-expanded={menuOpen}
                        aria-label="Toggle navigation"
                        className="rounded-full border border-stone-300 px-3 py-2 text-xs font-semibold"
                    >
                        {menuOpen ? 'Close' : 'Menu'}
                    </button>
                </div>
            </header>

            {menuOpen && (
                <nav className="fixed inset-x-4 top-20 z-50 grid gap-2 rounded-2xl border border-black/10 bg-ink p-4 text-white shadow-2xl lg:hidden">
                    {visibleNavItems.map((item) => (
                        <NavLink key={item.to} to={item.to} onClick={() => setMenuOpen(false)} className="rounded-xl px-4 py-3 text-sm hover:bg-white/10">
                            {item.label}
                        </NavLink>
                    ))}
                </nav>
            )}

            <main className="flex min-h-screen flex-col lg:pl-64">
                <div className="mx-auto w-full max-w-7xl flex-1 px-5 py-8 sm:px-8 sm:py-10 lg:px-10">{children}</div>
                <footer className="bg-ink text-stone-400">
                    <div className="mx-auto flex w-full max-w-7xl flex-col gap-5 px-5 py-10 sm:px-8 lg:px-10">
                        <Link to="/dashboard" className="group inline-flex items-center gap-3" aria-label="LUMA home">
                            <span className="grid size-11 place-items-center rounded-xl bg-paper"><img src="/logo-mark.png" alt="" className="size-10 object-contain" /></span>
                            <span className="text-lg font-bold tracking-[0.18em] text-white">LUMA</span>
                        </Link>
                        <p className="text-xs">LUMA is a study companion. Verify AI-generated material with Scripture and trusted sources.</p>
                        <nav aria-label="Footer navigation" className="flex flex-wrap gap-x-6 gap-y-2 text-sm">
                            <a href="/privacy" className="hover:text-acid">Privacy Policy</a>
                            <a href="/terms" className="hover:text-acid">Terms of Service</a>
                            <a href="/support" className="hover:text-acid">Contact Support</a>
                            <a href="/account-deletion" className="hover:text-acid">Account Deletion</a>
                        </nav>
                    </div>
                </footer>
            </main>
        </div>
    );
}
