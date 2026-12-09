/** Types of the Plan Builder API contract (docs/billing/PLAN_BUILDER_API.md). Nothing here carries plan data: it all comes from the API. */
export type FeatureClass = 'mandatory' | 'configurable' | 'included' | 'opt_in' | 'unavailable';

export interface CatalogFeature {
  key: string;
  label: string;
  description?: string | null;
  class: FeatureClass;
  depends_on: string[];
  plan_selectable: boolean;
  always_included: boolean;
  implemented?: boolean;
  /** False when the feature must never be named to customers (preview, public API). Absent = advertised. */
  advertised?: boolean;
  /** Why the feature cannot be chosen for a plan (from the catalog), or null. */
  unavailable_reason?: { code: 'opt_in' | 'unavailable' | 'not_offered' | 'not_yet_enforced' | string; message: string } | null;
}

export interface CatalogLimit {
  key: string;
  label: string;
  description?: string | null;
  unit: string;
  min: number;
  max: number;
  selectable: boolean;
}

export interface PlanCatalog { currency: string; interval: string; publication_enabled?: boolean; features: CatalogFeature[]; limits: CatalogLimit[] }

export type PlanStatus = 'draft' | 'published' | 'archived';
export type PlanVisibility = 'public' | 'private';
export type VersionStatus = 'published' | 'superseded' | 'draft';

export interface PlanVersion {
  id: string;
  version: number;
  name: string;
  description: string | null;
  price_minor: number;
  currency: string;
  interval: string;
  features: string[];
  limits: Record<string, number>;
  status: VersionStatus;
  published_at?: string | null;
  change_reason?: string | null;
  subscribers?: number | null;
}

export interface Plan {
  id: string;
  slug: string;
  internal_name: string;
  status: PlanStatus;
  visibility: PlanVisibility;
  display_order: number;
  is_recommended: boolean;
  current_version: PlanVersion | null;
  draft_version: PlanVersion | null;
  subscribers: number | null;
  updated_at: string;
  versions?: PlanVersion[];
}

export interface DraftPayload { name: string; description: string; price_minor: number; features: string[]; limits: Record<string, number> }
export interface CreatePlanPayload { slug: string; internal_name: string; visibility: PlanVisibility; display_order: number; draft: DraftPayload }
export interface PresentationPayload { internal_name?: string; visibility?: PlanVisibility; display_order?: number; is_recommended?: boolean; reason: string }
