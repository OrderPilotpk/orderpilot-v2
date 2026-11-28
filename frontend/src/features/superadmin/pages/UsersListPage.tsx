import { useState, useMemo } from 'react';
import { Link } from 'react-router-dom';
import { AdminHeader } from '../components/AdminHeader';
import { FilterBar } from '../components/FilterBar';
import { AdminDataTable } from '../components/AdminDataTable';
import { StatusBadge } from '../components/StatusBadge';
import { UserDetailModal } from '../modals/UserDetailModal';
import { User, UserRole, UserStatus } from '../mock/mockAdminData';
import { useSuperAdminUsers, useSuperAdminMutations } from '../../../hooks/useSuperAdmin';

const PAGE_SIZE = 10;

const selectClass =
  'min-h-11 rounded-lg border border-line-strong bg-paper px-3 text-base text-ink focus:border-accent focus:outline-none focus:ring-2 focus:ring-accent/30 sm:min-h-10 sm:text-sm';

export function UsersListPage() {
  const [searchQuery, setSearchQuery] = useState('');
  const [selectedRole, setSelectedRole] = useState<UserRole | 'all'>('all');
  const [selectedStatus, setSelectedStatus] = useState<UserStatus | 'all'>('all');
  const [currentPage, setCurrentPage] = useState(1);
  const [selectedUserDetail, setSelectedUserDetail] = useState<User | null>(null);

  const { data: apiResponse, isLoading } = useSuperAdminUsers({ search: searchQuery || undefined });
  const { sendPasswordReset } = useSuperAdminMutations();

  const usersList: User[] = useMemo(() => {
    if (apiResponse?.users && Array.isArray(apiResponse.users)) {
      return apiResponse.users.map((u: any) => ({
        id: u.id,
        businessId: u.businessId || undefined,
        businessName: u.businessName || 'Platform Admin',
        name: u.name,
        email: u.email,
        phone: u.phone || 'N/A',
        role: u.role || 'Staff',
        status: u.status || 'active',
        joinedAt: u.joinedAt || 'Recent',
        lastActiveAt: u.lastLoginAt || 'Not available',
        lastLoginAt: u.lastLoginAt || 'Not available',
        activityCount: 0,
      }));
    }
    return [];
  }, [apiResponse]);

  const filteredUsers = useMemo(
    () =>
      usersList.filter((u) => {
        if (selectedRole !== 'all' && u.role !== selectedRole) return false;
        if (selectedStatus !== 'all' && u.status !== selectedStatus) return false;
        return true;
      }),
    [usersList, selectedRole, selectedStatus],
  );

  // The list is filtered here, so it is also paged here: the pager used to say "page 2" while every row stayed on screen.
  const totalPages = Math.max(1, Math.ceil(filteredUsers.length / PAGE_SIZE));
  const page = Math.min(currentPage, totalPages);
  const pageUsers = filteredUsers.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);

  const isFiltered = searchQuery !== '' || selectedRole !== 'all' || selectedStatus !== 'all';
  const activeSummary = [
    selectedRole !== 'all' ? selectedRole : null,
    selectedStatus !== 'all' ? (selectedStatus === 'active' ? 'Active' : 'Disabled') : null,
    searchQuery ? `"${searchQuery}"` : null,
  ].filter(Boolean).join(' · ');

  const handleClearFilters = () => {
    setSearchQuery('');
    setSelectedRole('all');
    setSelectedStatus('all');
    setCurrentPage(1);
  };

  const handleToggleUserStatus = (userId: string, newStatus: UserStatus) => {
    if (selectedUserDetail && selectedUserDetail.id === userId) {
      setSelectedUserDetail({ ...selectedUserDetail, status: newStatus });
    }
  };

  const handleSendReset = async (email: string) => {
    try {
      await sendPasswordReset(email);
      alert(`Password reset instructions sent successfully to ${email}`);
    } catch (err: any) {
      alert(err?.message || `Failed to send password reset to ${email}`);
    }
  };

  const columns = [
    { key: 'user', label: 'User' },
    { key: 'business', label: 'Business' },
    { key: 'role', label: 'Role' },
    { key: 'status', label: 'Status' },
    { key: 'last_login', label: 'Last login' },
    { key: 'joined', label: 'Joined' },
    { key: 'actions', label: 'Actions', align: 'right' as const },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader title="Users" subtitle="Every owner, staff and admin account on the platform." />

      <FilterBar
        searchQuery={searchQuery}
        onSearchChange={(q) => {
          setSearchQuery(q);
          setCurrentPage(1);
        }}
        searchPlaceholder="Search users by name, email, phone or business…"
        isFiltered={isFiltered}
        activeSummary={activeSummary}
        onClearFilters={handleClearFilters}
        filters={
          <>
            <label className="flex flex-col gap-1 text-sm font-medium text-ink">
              Role
              <select
                value={selectedRole}
                onChange={(e) => {
                  setSelectedRole(e.target.value as any);
                  setCurrentPage(1);
                }}
                className={selectClass}
              >
                <option value="all">All roles</option>
                <option value="Owner">Owner</option>
                <option value="Manager">Manager</option>
                <option value="Staff">Staff</option>
                <option value="Super Admin">Super admin</option>
              </select>
            </label>
            <label className="flex flex-col gap-1 text-sm font-medium text-ink">
              Status
              <select
                value={selectedStatus}
                onChange={(e) => {
                  setSelectedStatus(e.target.value as any);
                  setCurrentPage(1);
                }}
                className={selectClass}
              >
                <option value="all">All statuses</option>
                <option value="active">Active</option>
                <option value="disabled">Disabled</option>
              </select>
            </label>
          </>
        }
      />

      <AdminDataTable
        columns={columns}
        isEmpty={!isLoading && filteredUsers.length === 0}
        emptyMessage={isFiltered ? 'No user matches these filters.' : 'No users yet.'}
        totalItems={filteredUsers.length}
        currentPage={page}
        totalPages={totalPages}
        onPageChange={setCurrentPage}
      >
        {pageUsers.map((u) => (
          <tr key={u.id} className="hover:bg-counter">
            <td className="px-4 py-3">
              <span className="block font-semibold text-ink">{u.name}</span>
              <span className="block text-xs text-ink-muted">{u.email}</span>
            </td>
            <td className="px-4 py-3">
              {u.businessId ? (
                <Link to={`/admin/businesses/${u.businessId}`} className="inline-flex min-h-11 items-center sm:min-h-0 font-medium text-ink hover:text-accent hover:underline">
                  {u.businessName}
                </Link>
              ) : (
                <span className="text-ink-muted">{u.businessName || 'Platform'}</span>
              )}
            </td>
            <td className="px-4 py-3">{u.role === 'Super Admin' ? 'Super admin' : u.role}</td>
            <td className="px-4 py-3"><StatusBadge status={u.status} /></td>
            <td className="px-4 py-3 text-ink-muted">{u.lastLoginAt}</td>
            <td className="px-4 py-3 text-ink-muted">{u.joinedAt}</td>
            <td className="px-4 py-3 text-right">
              <button
                type="button"
                onClick={() => setSelectedUserDetail(u)}
                aria-label={`View details for ${u.name}`}
                className="inline-flex min-h-11 items-center rounded-lg border border-line-strong bg-paper px-3 text-sm font-medium text-ink hover:bg-counter sm:min-h-9"
              >
                View details
              </button>
            </td>
          </tr>
        ))}
      </AdminDataTable>

      <UserDetailModal
        user={selectedUserDetail}
        isOpen={!!selectedUserDetail}
        onClose={() => setSelectedUserDetail(null)}
        onToggleStatus={handleToggleUserStatus}
        onSendReset={handleSendReset}
      />
    </div>
  );
}
