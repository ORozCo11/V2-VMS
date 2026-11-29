import ThemeToggle from '../components/ThemeToggle';
import SearchableSelect from '../components/SearchableSelect';
import ImpersonationPicker from '../components/ImpersonationPicker';
import EndImpersonationAction from '../components/EndImpersonationAction';
import { useLocation, useMatch, useNavigate } from 'react-router-dom';
import VMSLogo from '../components/VMSLogo';
import '../components/RoleDashboard.css';
import './SuperAdminWorkspace.css';
import { useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import 'leaflet/dist/leaflet.css';
import BoundaryReviewModal from '../components/BoundaryReviewModal';
import api from '../api/axios';
import Icon from '../components/Icon';
import WorkspaceFooter from '../components/WorkspaceFooter';
import { AdminConfirmDialog, AdminFilterField, AdminManagementCard, LocalSearchInput, PaginatedTable, StatusBadge, SuccessCelebration } from '../components/SuperAdminUI';
import { ActivityLogTab, ChangeEmailDrawer, CreateAdminDrawer, CredentialsDialog, PlatformOverview, ReplaceAdminDrawer, UsersTab } from './SuperAdminPanels';
import { AuthContext } from '../context/AuthContextObject';
import SupportCenterTab from './SupportCenterTab';


// Kept separate from every other role's landing route — a Super Admin never
// lands on the fleet-oriented Workspace.jsx shell, since RestrictSuperAdminScope
// (backend) blocks that account from all fleet-data endpoints anyway.



// Flat platform navigation preserves the existing module keys.
const TABS = [
  ['dashboard', 'Dashboard'], ['barangays', 'Barangay Management'], ['users', 'Users'],
  ['activity', 'Activity Log'], ['support', 'Support Center'],
];

const TAB_DESCRIPTIONS = {
  dashboard: 'See which barangays are live, which invitations are waiting, and what needs your attention.',
  barangays: 'Every barangay of the municipality. Invite its Administrator, replace one, or review a boundary.',
  users: 'Manage user accounts, roles, and who can log in.',
  activity: 'A chronological record of platform and Super Admin activity.',
  settings: 'Manage your Super Admin account settings and security.',
  support: 'Review and manage concerns submitted through the public Support Center.',
};

function UsersIcon() {
  return (
    <svg className="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" />
      <circle cx="9" cy="7" r="4" />
      <path d="M23 21v-2a4 4 0 0 0-3-3.87" />
      <path d="M16 3.13a4 4 0 0 1 0 7.75" />
    </svg>
  );
}

const TAB_ICONS = {
  barangays: <Icon name="pin" size={18} className="nav-icon" />,
  dashboard: <Icon name="grid" size={18} className="nav-icon" />,
  users: <UsersIcon />,
  activity: <Icon name="clipboard" size={18} className="nav-icon" />,
  settings: <Icon name="key" size={18} className="nav-icon" />,
  support: <Icon name="mail" size={18} className="nav-icon" />,
};

function ProfileMenu({ user, open, setOpen, onOpenSettings, onLogout }) {
  const initials = user.name ? user.name.split(' ').map((n) => n[0]).join('').slice(0, 2).toUpperCase() : 'U';
  return (
    <>
      <button className="profile-menu-trigger" type="button" onClick={() => setOpen((v) => !v)} aria-label="Account menu" aria-expanded={open}>
        <span className="profile-menu-avatar">{initials}</span>
      </button>
      {open && (
        <div className="profile-menu-dropdown">
          <div className="profile-menu-user">
            <span className="profile-menu-avatar">{initials}</span>
            <div className="profile-menu-user-info">
              <span className="profile-menu-name">{user.name}</span>
              <span className="profile-menu-role">{user.role}</span>
            </div>
          </div>
          <div className="profile-menu-divider" />
          <button className="profile-menu-item" type="button" onClick={() => { onOpenSettings(); setOpen(false); }}>
            <Icon name="key" size={15} /> My Settings
          </button>
          <div className="profile-menu-divider" />
          <button className="profile-menu-item profile-menu-item-danger" type="button" onClick={onLogout}>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" style={{ width: 15, height: 15 }}>
              <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
              <polyline points="16 17 21 12 16 7" />
              <line x1="21" y1="12" x2="9" y2="12" />
            </svg>
            Logout
          </button>
        </div>
      )}
    </>
  );
}

const apiError = (error, fallback) => { const data = error.response?.data; return (data?.errors && Object.values(data.errors)[0]?.[0]) || data?.message || fallback; };

function BarangayManagementTab({ barangays, users, onPromote, onConfirmBoundary, onDiscardBoundary, onBoundarySaved, initialFilter, onCreateAdmin, onReplaceAdmin, onChangeEmail, onRequestConfirmation }) {
  const [activeFilter, setActiveFilter] = useState(initialFilter || 'all');
  const [search, setSearch] = useState('');
  const [boundaryFilter] = useState('');
  const navigate = useNavigate();
  const detailRoute = useMatch('/superadmin/barangays/:barangayId');
  const managingId = detailRoute?.params.barangayId;
  const setManagingId = (id) => navigate(id == null ? '/superadmin/barangays' : `/superadmin/barangays/${id}`);
  const [pickedUserId, setPickedUserId] = useState('');
  const [reviewingBoundary, setReviewingBoundary] = useState(null);
  const [creatingFor, setCreatingFor] = useState(null);
  const [replacing, setReplacing] = useState(null);
  const [fixingEmail, setFixingEmail] = useState(null);
  const orphaned = barangays.filter((b) => !b.has_active_admin);
  const waiting = barangays.filter((b) => ['invited', 'expired'].includes(b.admin_status));
  const adminLabel = (b) => ({ active: 'Signed in', invited: 'Invited', expired: 'Invitation expired', none: 'No Administrator' }[b.admin_status] ?? 'No Administrator');
  // Barangays that already have an Administrator come first so the ones in use are not buried on page 3 of 4.
  const order = { expired: 0, invited: 1, active: 2, none: 3 };
  const sorted = [...barangays].sort((a, b) => (order[a.admin_status] ?? 3) - (order[b.admin_status] ?? 3) || String(a.name).localeCompare(String(b.name)));
  const boundaryStatus = (b) => b.boundary_status === 'verified' ? 'Reviewed' : b.boundary_status === 'needs_review' ? 'Needs Review' : 'Not Found';
  const filtered = sorted.filter((b) => (activeFilter === 'all' || activeFilter === 'active' && b.admin_status === 'active' || activeFilter === 'waiting' && ['invited', 'expired'].includes(b.admin_status) || activeFilter === 'orphaned' && !b.has_active_admin || activeFilter === 'boundary_review' && b.boundary_status === 'needs_review') && (!boundaryFilter || boundaryStatus(b) === boundaryFilter) && [b.name].join(' ').toLowerCase().includes(search.trim().toLowerCase()));
  const managing = barangays.find((b) => String(b.id) === managingId);
  const candidates = managing ? users.filter((account) => account.barangay_id === managing.id) : [];
  const adminBarangayIds = new Set(users.filter((account) => account.role === 'Admin').map((account) => account.barangay_id));
  const activeCandidates = candidates.filter((account) => account.is_active);
  const needsAdmin = (b) => !b.has_active_admin && !adminBarangayIds.has(b.id);
  const columns = [
    { label: 'ID', key: 'id', className: 'cell-center' },
    { label: 'Barangay', render: (b) => <strong>{b.name}</strong> },
    { label: 'Staff Count', key: 'staff_count' },
    { label: 'Administrator', render: (b) => <div className="sa-stacked"><StatusBadge value={adminLabel(b)} />{b.admin_name && <small className="muted">{b.admin_name}</small>}</div> },
    { label: 'Actions', render: (b) => <div className="sa-row-actions"><button type="button" className="ghost-button" onClick={() => { setManagingId(b.id); setPickedUserId(''); }}>View / Manage</button>{needsAdmin(b) && <button type="button" className="ghost-button sa-icon-button sa-icon-confirm" aria-label={`Create Admin for ${b.name}`} title="Create Admin" onClick={() => setCreatingFor(b)}><Icon name="plus" size={17} /></button>}</div> },
  ];
  return <div className="superadmin-tab">
    {!managingId && <AdminManagementCard summary={<div className="sa-segments">{[['all', 'All Barangays', barangays.length], ['active', 'Signed in', barangays.filter((b) => b.admin_status === 'active').length], ['waiting', 'Invited', waiting.length], ['orphaned', 'No Administrator', orphaned.length]].map(([key, label, count]) => <button key={key} type="button" aria-pressed={activeFilter === key} onClick={() => setActiveFilter(key)}>{label}<span>{count}</span></button>)}</div>} toolbar={<>
      <LocalSearchInput value={search} onChange={setSearch} placeholder="Search barangay..." />
    </>}><PaginatedTable rows={filtered} columns={columns} emptyIcon="pin" emptyMessage="No barangays found" emptyDescription="Try another search or adjust the location and status filters." /></AdminManagementCard>}
    {managingId && !managing && <p role="alert">Barangay not found. <button type="button" className="ghost-button" onClick={() => setManagingId(null)}>Back to Barangays</button></p>}
    {managing && <section className="sa-management-card sa-barangay-page">
      <header className="sa-barangay-page-header"><button type="button" className="ghost-button" onClick={() => setManagingId(null)}><Icon name="arrowLeft" size={15} />Back to Barangays</button><h2>{managing.name}</h2><p>{[managing.city_name, managing.province_name].filter(Boolean).join(', ')}</p></header>
      <div className="sa-barangay-page-grid">
      <dl className="sa-detail-list"><dt>Registered staff</dt><dd>{managing.staff_count}</dd><dt>Administrator</dt><dd>{managing.admin_name ? `${managing.admin_name} (${managing.admin_email})` : 'None yet'}</dd><dt>Status</dt><dd><StatusBadge value={adminLabel(managing)} /></dd></dl>
      {needsAdmin(managing) && <section className="sa-detail-section"><h3>Create Admin</h3><p>This barangay has no Administrator yet. Create the one Admin who will manage its Custodian and Maintenance accounts. A temporary password is emailed to them.</p><button type="button" className="primary-button" onClick={() => setCreatingFor(managing)}><Icon name="plus" size={15} />Create Admin</button></section>}
      {managing.has_active_admin && <section className="sa-detail-section"><h3>Administrator</h3><p>{['invited', 'expired'].includes(managing.admin_status) ? `${managing.admin_name} has not signed in yet. If the email is wrong, change it; the new address gets a fresh temporary password.` : 'Hand this barangay to someone else. The new Admin is invited by email and the current Admin is deactivated.'}</p><div className="sa-row-actions">{['invited', 'expired'].includes(managing.admin_status) && <button type="button" className="ghost-button" onClick={() => setFixingEmail(candidates.find((account) => account.role === 'Admin' && account.is_active))}>Change email</button>}<button type="button" className="ghost-button" onClick={() => setReplacing(managing)}>Replace Admin</button></div></section>}
      <section className="sa-detail-section sa-barangay-users"><h3>Users in this barangay</h3>{!candidates.length ? <p>No users yet.</p> : <ul className="sa-barangay-user-list">{candidates.map((account) => <li key={account.id}><div><strong>{account.name}</strong><span>{account.role}</span></div><StatusBadge value={account.is_active ? 'Active' : 'Inactive'} /></li>)}</ul>}</section>
      {!managing.has_active_admin && <section className="sa-detail-section"><h3>Recover Administrator</h3>{!activeCandidates.length ? <p>No active staff are available to promote.</p> : <><p>The barangay has no active Admin. Promote an existing staff member to Admin while keeping their current roles and assigned responsibilities, or invite a new Admin above.</p><AdminFilterField label="Staff member"><SearchableSelect value={pickedUserId} onChange={(event) => setPickedUserId(event.target.value)}><option value="">Select a staff member</option>{activeCandidates.map((account) => <option key={account.id} value={account.id}>{account.name} · {account.role}</option>)}</SearchableSelect></AdminFilterField><button type="button" className="primary-button" disabled={!pickedUserId} onClick={() => { const target = activeCandidates.find((account) => String(account.id) === pickedUserId); onRequestConfirmation({ title: 'Recover Administrator', message: `Promote ${target.name} to Admin for ${managing.name}?`, confirmLabel: 'Promote to Admin', variant: 'primary', onConfirm: async () => { const success = await onPromote(target); if (success) setManagingId(null); } }); }}>Promote to Admin</button></>}</section>}
      </div>
    </section>}
    {replacing && <ReplaceAdminDrawer barangay={replacing} current={candidates.find((account) => account.role === 'Admin' && account.is_active)} onClose={() => setReplacing(null)} onSubmit={async (b, form) => { const failure = await onReplaceAdmin(b, form); if (!failure) setReplacing(null); return failure; }} />}
    {fixingEmail && <ChangeEmailDrawer account={fixingEmail} onSubmit={onChangeEmail} onClose={() => setFixingEmail(null)} />}
    {creatingFor && <CreateAdminDrawer barangay={creatingFor} onClose={() => setCreatingFor(null)} onSubmit={async (b, form) => { const failure = await onCreateAdmin(b, form); if (!failure) setCreatingFor(null); return failure; }} />}
    {reviewingBoundary && <BoundaryReviewModal onSaved={onBoundarySaved} barangay={reviewingBoundary} onClose={() => setReviewingBoundary(null)} onConfirm={async () => { if (await onConfirmBoundary(reviewingBoundary)) setReviewingBoundary(null); }} onDiscard={async () => { if (await onDiscardBoundary(reviewingBoundary)) setReviewingBoundary(null); }} />}
  </div>;
}

function SettingsTab({ user, setNotice }) {
  const [oldPassword, setOldPassword] = useState('');
  const [newPassword, setNewPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [testing, setTesting] = useState(false);

  const submit = async (e) => {
    e.preventDefault();
    setSubmitting(true);
    try {
      await api.put('/profile/password', {
        old_password: oldPassword,
        new_password: newPassword,
        new_password_confirmation: confirmPassword,
      });
      setNotice({ type: 'success', text: 'Password updated.' });
      setOldPassword(''); setNewPassword(''); setConfirmPassword('');
    } catch (error) {
      setNotice({ type: 'error', text: error.response?.data?.message ?? 'Could not update password.' });
    } finally {
      setSubmitting(false);
    }
  };

  const sendTest = async () => {
    setTesting(true);
    try {
      const { data } = await api.post('/superadmin/test-email');
      setNotice({ type: 'success', text: data.message });
    } catch (error) {
      setNotice({ type: 'error', text: apiError(error, 'The test email could not be sent. Check the mail settings on the server.') });
    } finally {
      setTesting(false);
    }
  };

  return (
    <div className="superadmin-tab superadmin-settings-tab">
      <section className="sa-management-card sa-settings-card">
        <h3>Your account</h3>
        <dl className="sa-detail-list"><dt>Name</dt><dd>{user.name}</dd><dt>Email</dt><dd>{user.email}</dd><dt>Role</dt><dd>{user.role}</dd></dl>
      </section>
      <section className="sa-management-card sa-settings-card">
        <h3>Check that emails work</h3>
        <p>Accounts are given to each barangay by email. Send a test message to {user.email} before inviting anyone. If it does not arrive, the mail settings on the server need attention.</p>
        <button type="button" className="primary-button" onClick={sendTest} disabled={testing}><Icon name="mail" size={16} />{testing ? 'Sending…' : 'Send me a test email'}</button>
      </section>
      <section className="sa-management-card sa-settings-card">
        <h3>Change password</h3>
        <form className="smart-form" onSubmit={submit} style={{ maxWidth: 420 }}>
          <label>
            <span>Current Password</span>
            <input type="password" value={oldPassword} onChange={(e) => setOldPassword(e.target.value)} required autoComplete="off" />
          </label>
          <label>
            <span>New Password</span>
            <input type="password" value={newPassword} onChange={(e) => setNewPassword(e.target.value)} required minLength={8} autoComplete="new-password" />
          </label>
          <label>
            <span>Confirm New Password</span>
            <input type="password" value={confirmPassword} onChange={(e) => setConfirmPassword(e.target.value)} required minLength={8} autoComplete="new-password" />
          </label>
          <div className="form-actions">
            <button className="primary-button" type="submit" disabled={submitting}>{submitting ? 'Saving…' : 'Update Password'}</button>
          </div>
        </form>
      </section>
    </div>
  );
}

const PERIOD_ICONS = { morning: '🌅', noon: '☀️', afternoon: '🌤️', late_afternoon: '🌇', evening: '🌆', night: '🌙' };

/**
 * Dashboard banner. The greeting comes from GET /greeting: a random message for the current part of the day (Manila
 * time). It is fetched again exactly when that part of the day changes (next_change_at), so it always matches the clock.
 * The same response carries the account's location (Philippines › province › city) and facts about its city.
 */
function WelcomeBanner({ description }) {
  const [data, setData] = useState(null);
  useEffect(() => {
    let alive = true;
    let timer;
    const load = () => api.get('/greeting').then(({ data: next }) => {
      if (!alive) return;
      setData(next);
      const wait = Math.max(new Date(next.next_change_at).getTime() - Date.now(), 0) + 1000;
      timer = setTimeout(load, Math.min(wait, 6 * 60 * 60 * 1000));
    }).catch(() => { if (alive) timer = setTimeout(load, 60 * 1000); });
    load();
    return () => { alive = false; clearTimeout(timer); };
  }, []);

  const loc = data?.location;
  const crumbs = [loc?.country ?? 'Philippines', loc?.province, loc?.city].filter(Boolean);
  const meta = loc ? [
    loc.psgc_code && ['PSGC', loc.psgc_code],
    loc.region && ['Region', [loc.region.label, loc.region.name].filter(Boolean).join(' · ')],
    ['Barangays', loc.barangays],
    ['With an active Admin', `${loc.barangays_live} of ${loc.barangays}`],
    ['Active accounts', loc.active_accounts],
  ].filter(Boolean) : [];

  return (
    <div className="page-heading-row focus-branded-heading sa-welcome">
      <div className="page-heading-text">
        <nav className="sa-welcome-crumbs" aria-label="Location">
          <ol>{crumbs.map((crumb, i) => <li key={crumb} aria-current={i === crumbs.length - 1 ? 'location' : undefined}>{crumb}</li>)}</ol>
        </nav>
        <p className="sa-welcome-greeting" aria-live="polite">
          {data ? <><span aria-hidden="true">{PERIOD_ICONS[data.period] ?? '👋'}</span> {data.greeting}</> : ' '}
        </p>
        <h1>Welcome to VMS Admin! <span className="sa-welcome-place">{loc?.city ?? 'All Cities'} Dashboard</span></h1>
        <p>{description}</p>
        {meta.length > 0 && (
          <dl className="sa-welcome-meta">
            {meta.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}
          </dl>
        )}
      </div>
    </div>
  );
}

export default function SuperAdminWorkspace() {
  const { user, logout } = useContext(AuthContext);
  const shellRef = useRef(null);
  useEffect(() => {
    const shell = shellRef.current;
    const header = shell?.querySelector('.topbar');
    if (!header) return;
    const measure = () => shell.style.setProperty('--topbar-height', `${Math.ceil(header.getBoundingClientRect().height)}px`);
    const observer = new ResizeObserver(measure);
    observer.observe(header);
    measure();
    return () => observer.disconnect();
  }, [user?.id]);
  const navigate = useNavigate();
  const location = useLocation();
  const activeTab = location.pathname.split('/')[2] || 'dashboard';
  const validRoute = (TABS.some(([tab]) => tab === activeTab) || activeTab === 'settings')
    && (!location.pathname.split('/')[3] || activeTab === 'barangays' && /^\d+$/.test(location.pathname.split('/')[3]))
    && !location.pathname.split('/').slice(4).some(Boolean);
  const [barangayFilter, setBarangayFilter] = useState('all');
  const [credentials, setCredentials] = useState(null);
  const navigateTab = (tab, filter) => { navigate(`/superadmin/${tab}`); setMobileNavOpen(false); setBarangayFilter(filter || 'all'); window.scrollTo({ top: 0, behavior: 'instant' }); };
  // Always starts expanded — a collapsed sidebar should only ever be a
  // deliberate, in-session choice (the toggle button), never the default a
  // returning user lands on.
  const [isSidebarCollapsed, setIsSidebarCollapsed] = useState(false);
  // Phone-width drawer (the sidebar slides in over the page instead of
  // collapsing to an icon rail).
  const [mobileNavOpen, setMobileNavOpen] = useState(false);
  useEffect(() => {
    if (!mobileNavOpen) return undefined;
    const onKey = (e) => { if (e.key === 'Escape') setMobileNavOpen(false); };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [mobileNavOpen]);
  const toggleSidebar = () => {
    if (window.matchMedia('(max-width: 767px)').matches) {
      setMobileNavOpen((open) => !open);
      return;
    }
    setIsSidebarCollapsed((v) => !v);
  };
  const [showProfileMenu, setShowProfileMenu] = useState(false);
  const [notice, setNotice] = useState(null);
  const [celebration, setCelebration] = useState(null);
  const endCelebration = useCallback(() => setCelebration(null), []);
  const [confirmDialog, setConfirmDialog] = useState(null);
  const [confirmBusy, setConfirmBusy] = useState(false);
  const handleConfirmDialog = async () => {
    if (!confirmDialog?.onConfirm || confirmBusy) return;
    setConfirmBusy(true);
    try {
      await confirmDialog.onConfirm();
      setConfirmDialog(null);
    } catch (error) {
      setNotice({ type: 'error', text: apiError(error, 'That action could not be completed. Please try again.') });
    } finally {
      setConfirmBusy(false);
    }
  };

  const [barangays, setBarangays] = useState([]);
  const [users, setUsers] = useState([]);
  // Open concern reports, for the Support Center badge in the sidebar.
  const [openConcerns, setOpenConcerns] = useState(0);
  const [resourceLoading, setResourceLoading] = useState({ barangays: true, users: true });
  const [resourceErrors, setResourceErrors] = useState({});
  const loadVersion = useRef(0);
  const requiredResources = { dashboard: ['barangays'], barangays: ['barangays', 'users'], users: ['users'] };
  const loading = (requiredResources[activeTab] ?? []).some((key) => resourceLoading[key]);
  const loadError = (requiredResources[activeTab] ?? []).some((key) => resourceErrors[key]);

  const profileMenuRef = useRef(null);


  useEffect(() => {
    if (!notice) return;
    const t = setTimeout(() => setNotice(null), 4000);
    return () => clearTimeout(t);
  }, [notice]);

  // Each page waits only for its own datasets. Refreshes preserve form state,
  // and an unrelated slow or failed endpoint cannot hide healthy controls.
  const loadAll = useCallback(async ({ background = false } = {}) => {
    const version = ++loadVersion.current;
    const resources = [
      ['barangays', '/superadmin/barangays', setBarangays],
      ['users', '/superadmin/users', setUsers],
      ['concerns', '/superadmin/concern-reports', (rows) => setOpenConcerns(rows.filter((report) => !report.deleted_at && report.status === 'Open').length)],
    ];
    await Promise.allSettled(resources.map(async ([key, path, update]) => {
      try {
        const { data } = await api.get(path, { timeout: 15000 });
        if (version !== loadVersion.current) return;
        update(data);
        setResourceErrors((previous) => ({ ...previous, [key]: false }));
      } catch {
        if (!background && version === loadVersion.current) setResourceErrors((previous) => ({ ...previous, [key]: true }));
      } finally {
        if (version === loadVersion.current) setResourceLoading((previous) => ({ ...previous, [key]: false }));
      }
    }));
  }, []);

  useEffect(() => {
    // loadAll awaits the API batch before updating React state.
    loadAll();
    const refresh = () => { if (document.visibilityState === 'visible') loadAll({ background: true }); };
    const interval = setInterval(refresh, 30000);
    window.addEventListener('focus', refresh);
    return () => {
      clearInterval(interval);
      window.removeEventListener('focus', refresh);
    };
  }, [loadAll]);

  useEffect(() => {
    function handleClickOutside(event) {
      if (profileMenuRef.current && !profileMenuRef.current.contains(event.target)) {
        setShowProfileMenu(false);
      }
    }
    document.addEventListener('mousedown', handleClickOutside);
    return () => document.removeEventListener('mousedown', handleClickOutside);
  }, []);

  // Computed once here and handed to both DashboardTab and UsersTab so the
  // "Total Users" counts on the dashboard can never
  // drift from the "All Users" tab's own count badge — both read the same
  // Super-Admin-excluded list instead of each filtering independently.
  const visibleUsers = useMemo(() => users.filter((u) => u.role !== 'Super Admin'), [users]);

  const promoteToAdmin = async (target) => {
    if (!target) return;
    try {
      await api.put(`/superadmin/users/${target.id}/role`, { role: 'Admin', preserve_roles: true });
      setNotice({ type: 'success', text: `${target.name} is now this barangay's Admin.` });
      await loadAll();
      return true;
    } catch (error) {
      setNotice({ type: 'error', text: apiError(error, 'Could not promote this user. Refresh the page and try again.') });
      return false;
    }
  };

  const confirmBoundary = async (barangay) => {
    try {
      const { data } = await api.post(`/superadmin/barangays/${barangay.id}/boundary/confirm`);
      setNotice({ type: 'success', text: data.boundary_status === 'verified'
        ? `Boundary reviewed and applied for ${barangay.name}.`
        : `Outline applied for ${barangay.name} as an unverified reference. Upload an LGU-approved file to mark it reviewed.` });
      await loadAll();
      return true;
    } catch (error) {
      setNotice({ type: 'error', text: apiError(error, 'Could not confirm that boundary. Refresh the page and try again.') });
      return false;
    }
  };

  const discardBoundary = async (barangay) => {
    try {
      await api.delete(`/superadmin/barangays/${barangay.id}/boundary/pending`);
      setNotice({ type: 'success', text: `Candidate boundary discarded for ${barangay.name}.` });
      await loadAll();
      return true;
    } catch (error) {
      setNotice({ type: 'error', text: apiError(error, 'Could not discard that candidate boundary. Refresh the page and try again.') });
      return false;
    }
  };

  const changeRole = async (targetUser, role) => {
    if (role === targetUser.role && !(targetUser.roles ?? []).some((current) => current !== role)) return;
    try {
      await api.put(`/superadmin/users/${targetUser.id}/role`, { role });
      setNotice({ type: 'success', text: `${targetUser.name}'s role is now ${role}.` });
      await loadAll();
      return true;
    } catch (error) {
      setNotice({ type: 'error', text: apiError(error, 'Could not change that role. Check the Administrator rules for this barangay and try again.') });
      return false;
    }
  };

  const toggleActive = async (targetUser) => {
    try {
      await api.put(`/superadmin/users/${targetUser.id}/deactivate`);
      setNotice({ type: 'success', text: `${targetUser.name} is now inactive.` });
      await loadAll();
      return true;
    } catch (error) {
      setNotice({ type: 'error', text: apiError(error, 'Could not deactivate that account. Refresh the page and try again.') });
      return false;
    }
  };

  const showCredentials = (data, title, lead) => setCredentials({ title, lead, email: data.email, temporary_password: data.temporary_password, email_sent: data.email_sent });

  // Resolves to an error string (shown in the form) or undefined on success.
  const createAdmin = async (barangay, form) => {
    try {
      const { data } = await api.post(`/superadmin/barangays/${barangay.id}/admin`, form);
      showCredentials({ ...data, email: data.email ?? form.email }, 'Admin created', 'Admin created.');
      await loadAll();
    } catch (error) {
      return apiError(error, 'Could not create the Admin. Check the email address and try again.');
    }
  };

  const replaceAdmin = async (barangay, form) => {
    try {
      const { data } = await api.post(`/superadmin/barangays/${barangay.id}/replace-admin`, form);
      showCredentials({ ...data, email: data.email ?? form.email }, 'Admin replaced', `${(data.replaced ?? []).join(', ') || 'The previous Admin'} was deactivated. The new Admin is invited.`);
      await loadAll();
    } catch (error) {
      return apiError(error, 'Could not replace the Admin. Check the email address and try again.');
    }
  };

  // Resolves to an error string (shown in the form) or undefined on success.
  const changeEmail = async (target, email) => {
    try {
      const { data } = await api.put(`/superadmin/users/${target.id}/change-email`, { email });
      showCredentials({ ...data, email: data.email ?? email }, 'Email changed', 'Email changed. New temporary password issued.');
      await loadAll();
    } catch (error) {
      return apiError(error, 'Could not change that email. Try again.');
    }
  };

  const resendCredentials = async (target) => {
    try {
      const { data } = await api.post(`/superadmin/users/${target.id}/resend-credentials`);
      showCredentials({ ...data, email: data.email ?? target.email }, 'Credentials resent', 'New temporary password issued.');
      return true;
    } catch (error) {
      setNotice({ type: 'error', text: apiError(error, `Could not resend credentials to ${target.name}. Try again.`) });
      return false;
    }
  };

  const sendEmail = async (target, draft) => {
    try {
      const { data } = await api.post(`/superadmin/users/${target.id}/email`, draft);
      setCelebration({ title: 'Email Sent', detail: data.message });
      return true;
    } catch (error) {
      setNotice({ type: 'error', text: apiError(error, 'Could not send that email. Check the subject and message and try again.') });
      return false;
    }
  };

  const handleLogout = () => {
    setShowProfileMenu(false);
    logout();
  };

  if (!user) return null;

  return (
    // Scopes the modern <SearchableSelect> styling below (superadmin-shell select) to
    // just this portal — the main Workspace.jsx shell uses the same
    // "workspace" class name on its own <main>, so a bare Fragment here
    // couldn't be targeted on its own without also restyling every select
    // in the fleet-facing app.
    <div className="superadmin-shell" ref={shellRef}>
      <header className="topbar">
        <div className="topbar-left">
          <div className="topbar-brand-cluster">
            <button
              aria-label={isSidebarCollapsed ? 'Expand sidebar' : 'Collapse sidebar'}
              className="sidebar-toggle-btn"
              onClick={toggleSidebar}
              title={isSidebarCollapsed ? 'Expand sidebar' : 'Collapse sidebar'}
              type="button"
            >
              <Icon name="menu" size={24} />
            </button>
            <VMSLogo variant="blue" size={24} className="topbar-gear-icon" />
            <span className="vms-wordmark vms-wordmark-sm">vms</span>
          </div>
          <ImpersonationPicker user={user} />
        </div>

        <div className="topbar-right"><ThemeToggle /><EndImpersonationAction compact />
          <div className="profile-menu-container" ref={profileMenuRef}>
            <ProfileMenu
              user={user}
              open={showProfileMenu}
              setOpen={setShowProfileMenu}
              onOpenSettings={() => navigateTab('settings')}
              onLogout={handleLogout}
            />
          </div>
        </div>
      </header>

      <main className={`workspace${isSidebarCollapsed ? ' sidebar-collapsed' : ''}${mobileNavOpen ? ' mobile-nav-open' : ''}`}>
        <aside className={`sidebar${isSidebarCollapsed ? ' collapsed' : ''}`} id="superadmin-sidebar">
          <nav className="module-nav" aria-label="Super Admin modules">
            {TABS.map(([key, label]) => <button key={key} type="button" aria-label={label} aria-current={key === activeTab ? 'page' : undefined} className={key === activeTab ? 'active' : ''} onClick={() => navigateTab(key)} title={label}>
              {TAB_ICONS[key]}<span>{label}</span>{key === 'support' && openConcerns > 0 && <span className="module-nav-badge" aria-label={`${openConcerns} open concerns`}>{openConcerns > 99 ? '99+' : openConcerns}</span>}
            </button>)}

          </nav>
        </aside>
        {mobileNavOpen && <div className="mobile-nav-backdrop" onClick={() => setMobileNavOpen(false)} aria-hidden="true" />}

        <section className="content-area">
          {validRoute && activeTab === 'dashboard' ? <WelcomeBanner description={TAB_DESCRIPTIONS.dashboard} /> : (
            <div className="page-heading-row">
              <div className="page-heading-text">
                <h1>{!validRoute ? 'Page not found' : TABS.find(([k]) => k === activeTab)?.[1] ?? 'My Settings'}</h1>
                <p>{!validRoute ? 'This Super Admin page does not exist.' : TAB_DESCRIPTIONS[activeTab] ?? TAB_DESCRIPTIONS.settings}</p>
              </div>
            </div>
          )}

          {notice && (
            <div className={`toast-notice ${notice.type}`} role="alert">
              <div className="toast-notice-body">
                <Icon name={notice.type === 'success' ? 'checkCircle' : 'alert'} size={16} />
                <span>{notice.text}</span>
              </div>
              <button type="button" className="toast-notice-close" onClick={() => setNotice(null)} aria-label="Dismiss">
                <Icon name="close" size={13} />
              </button>
            </div>
          )}

          <div className="content-body">
            {!validRoute ? (
              <div className="sa-management-card"><p role="alert">Page not found. <button type="button" className="ghost-button" onClick={() => navigateTab('dashboard')}>Back to Platform Overview</button></p></div>
            ) : loading && !['activity', 'settings'].includes(activeTab) ? (
              <p className="muted" role="status">Loading platform data…</p>
            ) : loadError ? (
              <div className="sa-management-card"><p className="sa-load-error" role="alert">Data for this page could not be loaded. <button type="button" className="ghost-button" onClick={() => loadAll()}>Retry</button></p></div>
            ) : activeTab === 'dashboard' ? (
              <PlatformOverview barangays={barangays} openConcerns={openConcerns} onNavigate={navigateTab} />
            ) : activeTab === 'barangays' ? (
              <BarangayManagementTab
                onBoundarySaved={() => loadAll()}
                key={barangayFilter}
                initialFilter={barangayFilter}
                onCreateAdmin={createAdmin}
                onReplaceAdmin={replaceAdmin}
                onChangeEmail={changeEmail}
                onRequestConfirmation={setConfirmDialog}
                barangays={barangays}
                users={visibleUsers}
                onPromote={promoteToAdmin}
                onConfirmBoundary={confirmBoundary}
                onDiscardBoundary={discardBoundary}
              />
            ) : activeTab === 'users' ? (
              <UsersTab users={visibleUsers} onChangeRole={changeRole} onToggleActive={toggleActive} onResend={resendCredentials} onSendEmail={sendEmail} onChangeEmail={changeEmail} onRequestConfirmation={setConfirmDialog} />
            ) : activeTab === 'activity' ? (
              <ActivityLogTab />
            ) : activeTab === 'support' ? (
              <SupportCenterTab onRequestConfirmation={setConfirmDialog} onSuccess={setCelebration} onOpenCountChange={setOpenConcerns} />
            ) : (
              <SettingsTab user={user} setNotice={setNotice} />
            )}
          </div>
        </section>
      </main>

      <WorkspaceFooter />
      {credentials && <CredentialsDialog result={credentials} onClose={() => setCredentials(null)} />}
      <SuccessCelebration celebration={celebration} onDone={endCelebration} />
      <AdminConfirmDialog
        busy={confirmBusy}
        dialog={confirmDialog}
        onCancel={() => setConfirmDialog(null)}
        onConfirm={handleConfirmDialog}
      />
    </div>
  );
}
