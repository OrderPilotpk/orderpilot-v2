/**
 * Role helpers shared by the sidebar, the top-level queries and the pages.
 * They mirror what the server allows, so the dashboard never asks for something the signed-in role is refused
 * (a refused request is a wasted call and a red error in the browser console).
 */

/** Roles that may read subscription, plans and analytics (the server answers 403 to everyone else). */
const OWNER_AND_MANAGER = ['owner', 'manager'];

export function normaliseRole(role: unknown): string {
  return String(role ?? '').trim().toLowerCase();
}

/** True for the roles the server allows on subscription, plans and analytics. */
export function canReadSubscriptionAndAnalytics(role: unknown): boolean {
  return OWNER_AND_MANAGER.includes(normaliseRole(role));
}

/** The words shown under a person's name. Reads the role of the open business, never assumes "Owner". */
export function roleLabel(role: unknown, isSuperAdmin = false): string {
  if (isSuperAdmin) return 'Super admin';
  switch (normaliseRole(role)) {
    case 'owner':
      return 'Owner';
    case 'manager':
      return 'Manager';
    case 'operator':
      return 'Operator';
    default:
      return 'Team member';
  }
}
