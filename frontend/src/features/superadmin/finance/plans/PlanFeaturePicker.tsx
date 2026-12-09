import { Lock } from 'lucide-react';
import { Switch } from '../../../../components/ui/switch';
import { dependencyBlocker, featureUiState, groupFeatures } from './planLogic';
import type { PlanCatalog } from './planTypes';

interface Props {
  catalog: PlanCatalog;
  selected: string[];
  onToggle: (key: string, on: boolean) => void;
  /** Keys that are selected but miss a dependency (shown as a visible warning, not by colour alone). */
  problems?: Record<string, string>;
}

/**
 * Features grouped by what the administrator can do (always included / choose / cannot be chosen). Nothing here names a feature:
 * labels, descriptions and the reason a feature cannot be chosen all come from the catalog. A feature that cannot be chosen shows WHY
 * (not yet enforced, opt-in, unavailable, not offered, or a dependency that cannot be chosen) in text next to a disabled switch.
 */
export function PlanFeaturePicker({ catalog, selected, onToggle, problems = {} }: Props) {
  return (
    <div className="space-y-4" data-testid="feature-picker">
      {groupFeatures(catalog).map((group) => (
        <fieldset key={group.cls} className="rounded-xl border border-line p-3" data-testid={`feature-group-${group.cls}`}>
          <legend className="px-1 text-xs font-semibold uppercase tracking-wider text-ink-muted">{group.title}</legend>
          <ul className="divide-y divide-line">
            {group.features.map((feature) => {
              const info = featureUiState(feature);
              const id = `feature-${feature.key}`;
              const on = info.state === 'toggle' ? selected.includes(feature.key) : info.included;
              const blocker = info.state === 'toggle' ? dependencyBlocker(catalog, feature, selected) : null;
              const reason = info.reason ?? blocker;
              const problem = problems[feature.key];
              // Placeholder descriptions of features that are not offered ("Not available yet.") only repeat the reason: leave them out.
              const showDescription = !!feature.description && info.state !== 'unavailable' && info.state !== 'not-offered';
              const described = [
                showDescription ? `${id}-desc` : null,
                info.state !== 'toggle' ? `${id}-note` : null,
                reason ? `${id}-reason` : null,
                problem ? `${id}-problem` : null,
              ].filter(Boolean).join(' ');
              return (
                <li key={feature.key} className="flex items-start justify-between gap-3 py-2.5" data-testid={`feature-row-${feature.key}`} data-state={blocker ? 'blocked-by-dependency' : info.state}>
                  <div className="min-w-0">
                    <label htmlFor={id} className="block text-sm font-medium text-ink">{feature.label}</label>
                    {showDescription && <p className="text-xs text-ink-muted" id={`${id}-desc`}>{feature.description}</p>}
                    {info.state !== 'toggle' && (
                      <p className="mt-0.5 inline-flex items-center gap-1 text-xs font-medium text-ink-muted" id={`${id}-note`} data-testid={`feature-note-${feature.key}`}>
                        <Lock className="h-3 w-3" aria-hidden="true" />{info.label}
                      </p>
                    )}
                    {reason && <p className="mt-0.5 text-xs text-ink-muted" id={`${id}-reason`} data-testid={`feature-reason-${feature.key}`}>{reason}</p>}
                    {feature.depends_on.length > 0 && info.state === 'toggle' && !blocker && (
                      <p className="mt-0.5 text-xs text-ink-muted">Needs: {feature.depends_on.map((d) => catalog.features.find((f) => f.key === d)?.label ?? d).join(', ')}</p>
                    )}
                    {problem && <p role="alert" id={`${id}-problem`} className="mt-0.5 text-xs font-semibold text-danger" data-testid={`feature-problem-${feature.key}`}>{problem}</p>}
                  </div>
                  <Switch
                    id={id}
                    checked={on}
                    disabled={info.locked || !!blocker}
                    aria-describedby={described || undefined}
                    aria-invalid={problem ? true : undefined}
                    onCheckedChange={(next) => onToggle(feature.key, next)}
                    data-testid={`feature-switch-${feature.key}`}
                  />
                </li>
              );
            })}
          </ul>
        </fieldset>
      ))}
    </div>
  );
}
