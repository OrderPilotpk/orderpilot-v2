import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { Loader2 } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '../../../../components/ui/button';
import { Input } from '../../../../components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '../../../../components/ui/sheet';
import { PlanFeaturePicker } from './PlanFeaturePicker';
import { PlanPricingCard } from './PlanPricingCard';
import { usePlanMutations } from './planApi';
import {
  PUBLICATION_OFF_MESSAGE, dependencyMessage, isKebabSlug, mapPlanError, minorToRupeesInput, parseLimits, rupeesToMinor, selectableLimits, toggleFeature, validateDependencies,
  type PlanErrorInfo,
} from './planLogic';
import type { Plan, PlanCatalog, PlanVersion, PlanVisibility } from './planTypes';

interface Props {
  catalog: PlanCatalog;
  /** null = create a new plan. */
  plan: Plan | null;
  open: boolean;
  onClose: () => void;
  onPublish: (plan: Plan) => void;
  onCloseAutoFocus?: (event: Event) => void;
  canPublishNow: boolean;
}

const FIELD = 'mt-1 w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-base text-ink focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 sm:text-sm';

interface FieldControlProps { id: string; 'aria-invalid'?: true; 'aria-describedby'?: string }

/**
 * One labelled form control. The label contains ONLY the label text (so the accessible name is not polluted by hint or error text);
 * the hint and the error are separate elements wired up with aria-describedby, and an error also sets aria-invalid.
 */
function Field({ id, label, hint, error, children }: { id: string; label: string; hint?: string; error?: string; children: (props: FieldControlProps) => ReactNode }) {
  const describedBy = [hint ? `${id}-hint` : null, error ? `${id}-error` : null].filter(Boolean).join(' ');
  return (
    <div>
      <label htmlFor={id} className="block text-sm font-medium text-ink">{label}</label>
      {children({ id, 'aria-invalid': error ? true : undefined, 'aria-describedby': describedBy || undefined })}
      {hint && <p id={`${id}-hint`} className="mt-1 text-xs text-ink-muted">{hint}</p>}
      {error && <p id={`${id}-error`} role="alert" className="mt-1 text-xs font-semibold text-danger">{error}</p>}
    </div>
  );
}

function sourceVersion(plan: Plan | null): PlanVersion | null {
  return plan?.draft_version ?? plan?.current_version ?? null;
}

/**
 * Create a plan, or edit the plan's single open draft (starting from the published version when there is no draft yet).
 * Editing never touches the published version. Left: the form. Right (stacked below on phones): the live pricing-card preview.
 */
export function PlanEditorSheet({ catalog, plan, open, onClose, onPublish, onCloseAutoFocus, canPublishNow }: Props) {
  const mutations = usePlanMutations();
  const version = sourceVersion(plan);
  const [slug, setSlug] = useState('');
  const [internalName, setInternalName] = useState('');
  const [visibility, setVisibility] = useState<PlanVisibility>('public');
  const [displayOrder, setDisplayOrder] = useState('1');
  const [name, setName] = useState('');
  const [description, setDescription] = useState('');
  const [priceText, setPriceText] = useState('');
  const [features, setFeatures] = useState<string[]>([]);
  const [limitText, setLimitText] = useState<Record<string, string>>({});
  const [changeReason, setChangeReason] = useState('');
  const [notice, setNotice] = useState<string | null>(null);
  const [toggleNote, setToggleNote] = useState<string | null>(null);
  const [error, setError] = useState<PlanErrorInfo | null>(null);
  const [touched, setTouched] = useState(false);

  // Re-seed the form whenever the sheet opens for a plan.
  useEffect(() => {
    if (!open) return;
    const choosable = new Set(catalog.features.filter((f) => f.class === 'configurable' && f.plan_selectable).map((f) => f.key));
    setSlug(plan?.slug ?? '');
    setInternalName(plan?.internal_name ?? '');
    setVisibility(plan?.visibility ?? 'public');
    setDisplayOrder(String(plan?.display_order ?? 1));
    setName(version?.name ?? '');
    setDescription(version?.description ?? '');
    setPriceText(version ? minorToRupeesInput(version.price_minor) : '');
    setFeatures((version?.features ?? []).filter((k) => choosable.has(k)));
    setLimitText(Object.fromEntries(Object.entries(version?.limits ?? {}).map(([k, v]) => [k, String(v)])));
    setChangeReason('');
    setNotice(null); setToggleNote(null); setError(null); setTouched(false);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, plan?.id, version?.id]);

  const priceMinor = rupeesToMinor(priceText);
  const parsedLimits = useMemo(() => parseLimits(catalog, limitText), [catalog, limitText]);
  const issues = useMemo(() => validateDependencies(catalog, features), [catalog, features]);
  const problems = Object.fromEntries(issues.map((i) => [i.feature, dependencyMessage(catalog, i)]));

  const isCreate = plan === null;
  const fieldErrors: Record<string, string> = {};
  if (!name.trim()) fieldErrors.name = 'Enter the name customers will see.';
  if (priceMinor === null) fieldErrors.price = 'Enter a positive price in rupees, with at most two decimals.';
  if (isCreate && !isKebabSlug(slug)) fieldErrors.slug = 'Use lowercase letters, numbers and single hyphens (for example "my-plan").';
  if (isCreate && !internalName.trim()) fieldErrors.internal = 'Enter a name for the team.';
  if (isCreate && !/^\d+$/.test(displayOrder)) fieldErrors.order = 'Enter a whole number.';
  if (!isCreate && !changeReason.trim()) fieldErrors.reason = 'Enter why this draft is changing.';
  const hasErrors = Object.keys(fieldErrors).length > 0 || Object.keys(parsedLimits.errors).length > 0;

  const baseline = plan?.draft_version;
  const dirty = !baseline || baseline.name !== name || (baseline.description ?? '') !== description || baseline.price_minor !== priceMinor
    || JSON.stringify([...baseline.features].sort()) !== JSON.stringify([...features].sort()) || JSON.stringify(baseline.limits) !== JSON.stringify(parsedLimits.limits);

  const onToggle = (key: string, on: boolean) => {
    const result = toggleFeature(catalog, features, key, on);
    if (!result.ok) { setToggleNote(result.reason); return; }
    setFeatures(result.selected);
    setToggleNote(result.added.length ? `Also turned on what it needs: ${result.added.map((k) => catalog.features.find((f) => f.key === k)?.label ?? k).join(', ')}.` : null);
  };

  const save = async () => {
    setTouched(true); setError(null);
    if (hasErrors || priceMinor === null) {
      // Keyboard and screen-reader users: move focus to the first field that needs attention (the error text is wired to it).
      const order: Array<[string, string]> = [['internal', 'plan-internal-name'], ['slug', 'plan-slug'], ['order', 'plan-display-order'], ['name', 'plan-name'], ['price', 'plan-price'], ['reason', 'plan-change-reason']];
      const firstLimit = Object.keys(parsedLimits.errors)[0];
      const target = order.find(([key]) => fieldErrors[key])?.[1] ?? (firstLimit ? `plan-limit-${firstLimit}` : null);
      if (target) document.getElementById(target)?.focus();
      return;
    }
    const draft = { name: name.trim(), description: description.trim(), price_minor: priceMinor, features, limits: parsedLimits.limits };
    try {
      if (isCreate) {
        await mutations.create.mutateAsync({ slug, internal_name: internalName.trim(), visibility, display_order: Number(displayOrder), draft });
        toast.success('Plan created with a draft version.');
      } else {
        await mutations.saveDraft.mutateAsync({ id: plan.id, ...draft, change_reason: changeReason.trim() });
        toast.success('Draft saved. The published version is unchanged.');
      }
      onClose();
    } catch (e) {
      setError(mapPlanError(e, catalog));
    }
  };

  const pending = mutations.create.isPending || mutations.saveDraft.isPending;
  const show = (key: string) => (touched ? fieldErrors[key] : undefined);

  return (
    <Sheet open={open} onOpenChange={(next) => { if (!next && !pending) onClose(); }}>
      <SheetContent className="w-full overflow-y-auto sm:max-w-5xl lg:max-w-5xl" data-testid="plan-editor" onCloseAutoFocus={onCloseAutoFocus}>
        <SheetHeader>
          <SheetTitle>{isCreate ? 'New plan' : `Edit draft: ${plan.internal_name}`}</SheetTitle>
          <SheetDescription>
            {isCreate ? 'Creates the plan with a draft version. Nothing is visible to customers until you publish.' : 'Changes go to the draft. The published version stays exactly as it is until you publish the draft.'}
          </SheetDescription>
        </SheetHeader>

        <div className="grid flex-1 gap-6 py-4 lg:grid-cols-[minmax(0,1fr)_20rem]">
          <form className="min-w-0 space-y-5" onSubmit={(e) => { e.preventDefault(); void save(); }} noValidate aria-label="Plan form">
            {isCreate && (
              <section className="space-y-3 rounded-xl border border-line p-4" aria-label="Plan identity">
                <h3 className="text-sm font-semibold text-ink">Plan identity</h3>
                <Field id="plan-internal-name" label="Internal name" error={show('internal')}>
                  {(p) => <Input value={internalName} onChange={(e) => setInternalName(e.target.value)} className="mt-1" {...p} />}
                </Field>
                <Field id="plan-slug" label="Slug" hint="Lowercase kebab-case, unique. It cannot be changed after the first publish." error={show('slug')}>
                  {(p) => <Input value={slug} onChange={(e) => setSlug(e.target.value)} className="mt-1" {...p} />}
                </Field>
                <div className="grid gap-3 sm:grid-cols-2">
                  <Field id="plan-visibility" label="Visibility">
                    {(p) => (
                      <select value={visibility} onChange={(e) => setVisibility(e.target.value as PlanVisibility)} className={FIELD} {...p}>
                        <option value="public">Public</option>
                        <option value="private">Private</option>
                      </select>
                    )}
                  </Field>
                  <Field id="plan-display-order" label="Display order" error={show('order')}>
                    {(p) => <Input inputMode="numeric" value={displayOrder} onChange={(e) => setDisplayOrder(e.target.value)} className="mt-1" {...p} />}
                  </Field>
                </div>
              </section>
            )}

            <section className="space-y-3 rounded-xl border border-line p-4" aria-label="Customer-facing details">
              <h3 className="text-sm font-semibold text-ink">Customer-facing details</h3>
              <Field id="plan-name" label="Plan name" error={show('name')}>
                {(p) => <Input value={name} onChange={(e) => setName(e.target.value)} data-testid="field-name" className="mt-1" {...p} />}
              </Field>
              <Field id="plan-description" label="Description">
                {(p) => <textarea value={description} onChange={(e) => setDescription(e.target.value)} rows={3} className={FIELD} data-testid="field-description" {...p} />}
              </Field>
              <Field
                id="plan-price"
                label="Price per month (rupees)"
                hint={priceMinor ? `Stored as ${priceMinor.toLocaleString('en-PK')} minor units (paisa).` : 'Whole rupees or up to two decimals.'}
                error={show('price')}
              >
                {(p) => <Input inputMode="decimal" value={priceText} onChange={(e) => setPriceText(e.target.value)} data-testid="field-price" className="mt-1" {...p} />}
              </Field>
            </section>

            <section className="space-y-2" aria-label="Features">
              <h3 className="text-sm font-semibold text-ink">Features</h3>
              <PlanFeaturePicker catalog={catalog} selected={features} onToggle={onToggle} problems={problems} />
              <p role="status" className="min-h-5 text-xs font-medium text-ink-muted" data-testid="toggle-note">{toggleNote}</p>
              {issues.length > 0 && (
                <div role="alert" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="dependency-warning">
                  <p className="font-semibold">This plan cannot be published yet:</p>
                  <ul className="list-disc pl-5">{issues.map((i) => <li key={i.feature}>{dependencyMessage(catalog, i)}</li>)}</ul>
                </div>
              )}
            </section>

            {selectableLimits(catalog).length > 0 && (
              <section className="space-y-3 rounded-xl border border-line p-4" aria-label="Limits">
                <h3 className="text-sm font-semibold text-ink">Limits</h3>
                {selectableLimits(catalog).map((limit) => (
                  <Field
                    key={limit.key}
                    id={`plan-limit-${limit.key}`}
                    label={`${limit.label} (${limit.unit})`}
                    hint={`${limit.description ? `${limit.description} ` : ''}Allowed: ${limit.min.toLocaleString('en-PK')} to ${limit.max.toLocaleString('en-PK')}. Leave empty for no limit.`}
                    error={parsedLimits.errors[limit.key]}
                  >
                    {(p) => (
                      <Input
                        inputMode="numeric"
                        value={limitText[limit.key] ?? ''}
                        onChange={(e) => setLimitText({ ...limitText, [limit.key]: e.target.value })}
                        data-testid={`limit-${limit.key}`}
                        className="mt-1"
                        {...p}
                      />
                    )}
                  </Field>
                ))}
              </section>
            )}

            {!isCreate && (
              <Field id="plan-change-reason" label="Reason for this change (required)" error={show('reason')}>
                {(p) => <textarea value={changeReason} onChange={(e) => setChangeReason(e.target.value)} rows={2} required className={FIELD} data-testid="field-change-reason" {...p} />}
              </Field>
            )}

            {error && (
              <div role="alert" className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-danger" data-testid="editor-error">
                <p className="font-semibold">{error.message}</p>
                {error.items.length > 0 && <ul className="mt-1 list-disc pl-5">{error.items.map((i) => <li key={i}>{i}</li>)}</ul>}
              </div>
            )}
            {notice && <p role="status" className="text-sm text-ink-muted">{notice}</p>}
          </form>

          <aside className="min-w-0 lg:sticky lg:top-0 lg:self-start" aria-label="Preview">
            <h3 className="mb-3 text-sm font-semibold text-ink">Preview (as customers will see it)</h3>
            <PlanPricingCard catalog={catalog} input={{ name, description, priceMinor, features, limits: parsedLimits.limits, isRecommended: plan?.is_recommended ?? false }} />
          </aside>
        </div>

        <SheetFooter className="gap-2 sm:space-x-0">
          <Button type="button" variant="outline" onClick={onClose} disabled={pending}>Cancel</Button>
          {plan?.draft_version && !dirty && (
            <Button type="button" variant="outline" onClick={() => onPublish(plan)} disabled={!canPublishNow} title={canPublishNow ? undefined : PUBLICATION_OFF_MESSAGE} data-testid="editor-publish">Publish this draft…</Button>
          )}
          <Button type="button" onClick={() => void save()} disabled={pending} data-testid="editor-save">
            {pending && <Loader2 className="mr-2 h-4 w-4 animate-spin" aria-hidden="true" />}{isCreate ? 'Create plan' : 'Save draft'}
          </Button>
        </SheetFooter>
      </SheetContent>
    </Sheet>
  );
}
