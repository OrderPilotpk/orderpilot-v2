import { Lock } from 'lucide-react';
import { Switch } from '../../../../components/ui/switch';
import { featureUiState, groupFeatures } from './planLogic';
import type { PlanCatalog } from './planTypes';

interface Props {
  catalog: PlanCatalog;
  selected: string[];
  onToggle: (key: string, on: boolean) => void;
  /** Keys that are selected but miss a dependency (shown as a visible warning, not by colour alone). */
  problems?: Record<string, string>;
}

/** Features grouped by catalog class, in the exact states of the contract table. Nothing here names a feature: labels come from the catalog. */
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
              return (
                <li key={feature.key} className="flex items-start justify-between gap-3 py-2.5" data-testid={`feature-row-${feature.key}`} data-state={info.state}>
                  <div className="min-w-0">
                    <label htmlFor={id} className="block text-sm font-medium text-ink">{feature.label}</label>
                    {feature.description && <p className="text-xs text-ink-muted" id={`${id}-desc`}>{feature.description}</p>}
                    {info.state !== 'toggle' && (
                      <p className="mt-0.5 inline-flex items-center gap-1 text-xs font-medium text-ink-muted" data-testid={`feature-note-${feature.key}`}>
                        <Lock className="h-3 w-3" aria-hidden="true" />{info.label}
                      </p>
                    )}
                    {feature.depends_on.length > 0 && info.state === 'toggle' && (
                      <p className="mt-0.5 text-xs text-ink-muted">Needs: {feature.depends_on.map((d) => catalog.features.find((f) => f.key === d)?.label ?? d).join(', ')}</p>
                    )}
                    {problems[feature.key] && <p role="alert" className="mt-0.5 text-xs font-semibold text-danger" data-testid={`feature-problem-${feature.key}`}>{problems[feature.key]}</p>}
                  </div>
                  <Switch
                    id={id}
                    checked={on}
                    disabled={info.locked}
                    aria-describedby={feature.description ? `${id}-desc` : undefined}
                    aria-label={undefined}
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
