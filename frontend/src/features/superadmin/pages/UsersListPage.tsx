import { useState, useMemo } from 'react';
import { useNavigate } from 'react-router-dom';
import { Users, Eye, KeyRound, ShieldAlert, ExternalLink, RefreshCw } from 'lucide-react';
import { AdminHeader } from '../components/AdminHeader';
import { FilterBar } from '../components/FilterBar';
import { AdminDataTable } from '../components/AdminDataTable';
import { StatusBadge } from '../components/StatusBadge';
import { UserDetailModal } from '../modals/UserDetailModal';
import { User, UserRole, UserStatus } from '../mock/mockAdminData';
import { useSuperAdminUsers, useSuperAdminMutations } from '../../../hooks/useSuperAdmin';

export function UsersListPage() {
  const navigate = useNavigate();

  const [searchQuery, setSearchQuery] = useState('');
  const [selectedRole, setSelectedRole] = useState<UserRole | 'all'>('all');
  const [selectedStatus, setSelectedStatus] = useState<UserStatus | 'all'>('all');
  const [currentPage, setCurrentPage] = useState(1);
  const [selectedUserDetail, setSelectedUserDetail] = useState<User | null>(null);

  // Real API Query & Mutations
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

  const filteredUsers = useMemo(() => {
    return usersList.filter((u) => {
      if (selectedRole !== 'all' && u.role !== selectedRole) return false;
      if (selectedStatus !== 'all' && u.status !== selectedStatus) return false;
      return true;
    });
  }, [usersList, selectedRole, selectedStatus]);

  const isFiltered = searchQuery !== '' || selectedRole !== 'all' || selectedStatus !== 'all';

  const handleClearFilters = () => {
    setSearchQuery('');
    setSelectedRole('all');
    setSelectedStatus('all');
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
    { key: 'last_login', label: 'Last Login' },
    { key: 'joined', label: 'Joined' },
    { key: 'actions', label: 'Actions', align: 'right' as const },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title="Users"
        subtitle="Platform-wide user and staff account management."
      />

      <FilterBar
        searchQuery={searchQuery}
        onSearchChange={setSearchQuery}
        searchPlaceholder="Search users by name, email, phone, or business..."
        isFiltered={isFiltered}
        onClearFilters={handleClearFilters}
        filters={
          <>
            <select
              value={selectedRole}
              onChange={(e) => setSelectedRole(e.target.value as any)}
              className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary text-brand-navy"
            >
              <option value="all">Role: All</option>
              <option value="Owner">Owner</option>
              <option value="Manager">Manager</option>
              <option value="Staff">Staff</option>
              <option value="Super Admin">Super Admin</option>
            </select>

            <select
              value={selectedStatus}
              onChange={(e) => setSelectedStatus(e.target.value as any)}
              className="px-2.5 py-1 text-xs border border-brand-border rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-primary text-brand-navy"
            >
              <option value="all">Status: All</option>
              <option value="active">Active</option>
              <option value="disabled">Disabled</option>
            </select>
          </>
        }
      />

      <AdminDataTable
        columns={columns}
        isEmpty={filteredUsers.length === 0}
        totalItems={filteredUsers.length}
        currentPage={currentPage}
        totalPages={Math.ceil(filteredUsers.length / 10) || 1}
        onPageChange={setCurrentPage}
      >
        {filteredUsers.map((u) => (
          <tr key={u.id} className="hover:bg-brand-bg/50 transition-colors">
            <td className="px-4 py-3 font-semibold text-brand-navy">
              <div className="flex items-center gap-2.5">
                <div className="w-8 h-8 rounded-full bg-purple-600 flex items-center justify-center font-bold text-white text-xs shrink-0">
                  {u.name.charAt(0)}
                </div>
                <div>
                  <div className="font-bold text-brand-navy">{u.name}</div>
                  <div className="text-[11px] text-brand-muted">{u.email}</div>
                </div>
              </div>
            </td>

            <td className="px-4 py-3 text-brand-slate font-medium">
              {u.businessName ? (
                <div
                  onClick={() => u.businessId && navigate(`/admin/businesses/${u.businessId}`)}
                  className="hover:text-brand-primary hover:underline cursor-pointer flex items-center gap-1 font-semibold"
                >
                  {u.businessName} <ExternalLink className="w-3 h-3" />
                </div>
              ) : (
                <span className="text-slate-400 font-normal">Platform Global</span>
              )}
            </td>

            <td className="px-4 py-3">
              {u.role === 'Owner' ? (
                <span className="font-bold px-2.5 py-0.5 rounded bg-amber-100 text-amber-800 border border-amber-200">
                  Owner
                </span>
              ) : (
                <span className="font-medium text-brand-slate">{u.role}</span>
              )}
            </td>

            <td className="px-4 py-3">
              <StatusBadge status={u.status} />
            </td>

            <td className="px-4 py-3 text-brand-muted">{u.lastLoginAt}</td>

            <td className="px-4 py-3 text-brand-muted">{u.joinedAt}</td>

            <td className="px-4 py-3 text-right">
              <button
                onClick={() => setSelectedUserDetail(u)}
                className="px-2.5 py-1 text-xs font-semibold text-brand-navy bg-white hover:bg-brand-bg rounded-lg border border-brand-border shadow-xs"
              >
                View Details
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
