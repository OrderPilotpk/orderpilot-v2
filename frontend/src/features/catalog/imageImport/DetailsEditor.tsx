import { useId } from 'react';
import { formatPKR, cn } from '../../../lib/utils';
import { addOnState, DIETARY_OPTIONS, SPICE_OPTIONS, type ReviewAddOn, type ReviewDetails, type ReviewRow } from './reviewRows';

const label = 'mb-1 block text-xs font-medium text-ink';
const hint = 'mt-1 text-xs text-ink-muted';
const field = 'w-full rounded-md border border-line bg-paper px-2 py-1.5 text-sm text-ink focus-visible:border-accent';

/**
 * The AI-suggested "details for the assistant" of one review row, every field editable (the same fields and options as the menu
 * item form). Suggested add-ons show where their price comes from; one without a menu item needs the owner's price to be added.
 */
export function DetailsEditor({ row, rows, onChange }: { row: ReviewRow; rows: ReviewRow[]; onChange: (patch: Partial<ReviewDetails>) => void }) {
  const ids = useId();
  const d = row.details;
  if (!d) return null;

  const updateAddOn = (key: string, patch: Partial<ReviewAddOn>) => onChange({ addOns: d.addOns.map((a) => (a.key === key ? { ...a, ...patch } : a)) });

  return (
    <div className="space-y-3 rounded-lg border border-line bg-counter/60 p-3" data-testid={`details-editor-${row.key}`}>
      <p className="text-xs text-ink-muted">AI suggested, please check. The WhatsApp assistant uses these to answer customers about this dish.</p>

      {row.description.trim() === '' && (
        <div>
          <label htmlFor={`${ids}-desc`} className={label}>Description</label>
          <input id={`${ids}-desc`} value={d.description} maxLength={500} dir="auto" onChange={(e) => onChange({ description: e.target.value })} className={field} />
        </div>
      )}

      <div>
        <label htmlFor={`${ids}-aliases`} className={label}>Other names customers use</label>
        <input id={`${ids}-aliases`} value={d.aliases} dir="auto" onChange={(e) => onChange({ aliases: e.target.value })} className={field} aria-describedby={`${ids}-aliases-hint`} />
        <p id={`${ids}-aliases-hint`} className={hint}>Separate them with commas.</p>
      </div>

      <div>
        <label htmlFor={`${ids}-ingredients`} className={label}>Ingredients</label>
        <input id={`${ids}-ingredients`} value={d.ingredients} dir="auto" onChange={(e) => onChange({ ingredients: e.target.value })} className={field} aria-describedby={`${ids}-ingredients-hint`} />
        <p id={`${ids}-ingredients-hint`} className={hint}>Typical ingredients, guessed by AI. Customers may ask about them, so make sure they match your recipe.</p>
      </div>

      <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div>
          <label htmlFor={`${ids}-spice`} className={label}>Spice</label>
          <select id={`${ids}-spice`} value={d.spiceLevel} onChange={(e) => onChange({ spiceLevel: e.target.value })} className={field}>
            <option value="">Not set</option>
            {SPICE_OPTIONS.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </select>
        </div>
        <div>
          <label htmlFor={`${ids}-diet`} className={label}>Dietary type</label>
          <select id={`${ids}-diet`} value={d.dietaryType} onChange={(e) => onChange({ dietaryType: e.target.value })} className={field}>
            <option value="">Not set</option>
            {DIETARY_OPTIONS.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </select>
        </div>
        <div>
          <label htmlFor={`${ids}-serving`} className={label}>Serves</label>
          <input id={`${ids}-serving`} value={d.servingSize} maxLength={100} placeholder="e.g. 1 person" onChange={(e) => onChange({ servingSize: e.target.value })} className={field} />
        </div>
        <div>
          <label htmlFor={`${ids}-prep`} className={label}>Prep time (minutes)</label>
          <input id={`${ids}-prep`} type="number" inputMode="numeric" min="0" value={d.prepTime} placeholder="e.g. 15" onChange={(e) => onChange({ prepTime: e.target.value })} className={cn(field, 'tabular-nums')} />
        </div>
      </div>

      {d.addOns.length > 0 && (
        <fieldset>
          <legend className={label}>Suggested add-ons</legend>
          <ul className="space-y-1.5">
            {d.addOns.map((a) => {
              const state = addOnState(a, rows);
              const linked = Boolean((a.itemId && a.itemPrice !== null) || (a.row && rows.some((r) => r.key === a.row)));
              return (
                <li key={a.key} className="flex flex-wrap items-center gap-2 text-sm" data-testid={`addon-${a.key}`} data-included={state.included ? 'true' : 'false'}>
                  <input type="checkbox" checked={a.selected} onChange={(e) => updateAddOn(a.key, { selected: e.target.checked })} aria-label={`Include add-on ${a.name || 'suggestion'}`} className="h-4 w-4" />
                  {linked ? (
                    <span className="min-w-0 flex-1 truncate text-ink">{a.name}</span>
                  ) : (
                    <input value={a.name} dir="auto" onChange={(e) => updateAddOn(a.key, { name: e.target.value })} aria-label="Add-on name" className={cn(field, 'min-w-0 flex-1 py-1')} />
                  )}
                  {linked ? (
                    <span className="shrink-0 text-xs tabular-nums text-ink-muted">
                      {state.price !== null ? formatPKR(state.price) : 'No price yet'} · {a.itemId ? 'on your menu' : 'from this import'}
                    </span>
                  ) : (
                    <input
                      value={a.price}
                      inputMode="decimal"
                      placeholder="Price"
                      aria-label={`${a.name || 'Add-on'} price`}
                      onChange={(e) => updateAddOn(a.key, { price: e.target.value, selected: a.selected || e.target.value.trim() !== '' })}
                      className={cn(field, 'w-24 shrink-0 py-1 text-right tabular-nums', state.included === false && state.reason === 'needs_price' && 'border-danger')}
                    />
                  )}
                  {!state.included && state.reason === 'needs_price' && <span className="w-full text-xs text-danger">Add a price to include it.</span>}
                  {!state.included && state.reason === 'row_needs_price' && <span className="w-full text-xs text-danger">Add a price to {a.name} above to include it.</span>}
                </li>
              );
            })}
          </ul>
          <p className={hint}>Suggestions without a price on your menu stay out until you enter one.</p>
        </fieldset>
      )}
    </div>
  );
}
