import { useWorkspaceStore } from '../store/workspace.store';
import { premiumLockFor, type PremiumFeature, type PremiumLock } from '../lib/premiumAccess';

/**
 * The one place a screen asks "does this restaurant's plan include this module?". It reads the entitlements Laravel reported (the
 * same answer the sidebar lock, the locked page and the API use), so a widget, a link or a status chip can never stay usable after its
 * module is locked. Returns null while the module is available.
 */
export function useFeatureLock(feature: PremiumFeature): PremiumLock | null {
  const features = useWorkspaceStore((s) => s.currentWorkspace.features);
  const entitlements = useWorkspaceStore((s) => s.currentWorkspace.entitlements);
  const isSuperAdmin = useWorkspaceStore((s) => Boolean(s.currentUser?.is_superadmin));
  return premiumLockFor(feature, features, isSuperAdmin, entitlements);
}

export function useFeatureAvailable(feature: PremiumFeature): boolean {
  return useFeatureLock(feature) === null;
}

/** WhatsApp is part of the plan when its connection is (the connection is the foundation of the inbox and the assistant). */
export function useWhatsAppInPlan(): boolean {
  return useFeatureAvailable('meta_cloud_api');
}
