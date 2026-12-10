import { useContext, useEffect, useState } from 'react';
import { ModuleLockNotice } from '../../components/shared/ModuleLockNotice';
import { createPortal } from 'react-dom';
import { Navigate, UNSAFE_DataRouterContext, useBlocker } from 'react-router-dom';
import { useWorkspaceStore } from '../../store/workspace.store';
import { Loader2, X } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Skeleton } from '../../components/ui/skeleton';
import { Switch } from '../../components/ui/switch';
import { MAX_ANNOUNCEMENT, WEBSITE_FONTS, type WebsiteFont } from '../../api/website.api';
import { BannerList } from './BannerList';
import { PhonePreview } from './PhonePreview';
import { useWebsiteDraft } from './useWebsiteDraft';

/** The page's own shape while it loads (same look as the other pages' loading state): form cards beside the phone. */
function WebsiteSkeleton() {
  return (
    <div className="mx-auto w-full max-w-6xl p-4 sm:p-6" role="status" aria-label="Loading website settings">
      <div className="grid gap-4 lg:grid-cols-12">
        <div className="space-y-5 lg:col-span-8">
          {[0, 1, 2].map((card) => (
            <div className="space-y-4 rounded-xl border border-line bg-paper p-5 shadow-sm" key={card}>
              <Skeleton className="h-6 w-44" />
              <Skeleton className="h-11 w-full rounded-md" />
              <Skeleton className="h-11 w-2/3 rounded-md" />
            </div>
          ))}
        </div>
        <div className="hidden lg:col-span-4 lg:block">
          <Skeleton className="mx-auto h-[540px] w-[270px] rounded-[2.5rem]" />
        </div>
      </div>
    </div>
  );
}

const HEX = /^#[0-9a-f]{6}$/i;
const SWATCHES = ['#15803d', '#b91c1c', '#1d4ed8', '#6b21a8', '#c2410c', '#0f766e', '#be185d', '#1f2937'];
const LEAVE_MESSAGE = 'You have unsaved changes on the Website tab. Leave without saving?';

/** Asks before in-app navigation while there are unsaved changes (only works inside a data router, like the real app). */
function LeaveGuard({ when }: { when: boolean }) {
  const blocker = useBlocker(when);
  useEffect(() => {
    if (blocker.state !== 'blocked') return;
    if (window.confirm(LEAVE_MESSAGE)) blocker.proceed();
    else blocker.reset();
  }, [blocker]);
  return null;
}

/** True from 1024 px up: there the preview sits beside the form (scaled to fit its column); below it, a button opens it full screen. */
function useIsDesktop(): boolean {
  const query = '(min-width: 1024px)';
  const [matches, setMatches] = useState(() => (typeof window.matchMedia === 'function' ? window.matchMedia(query).matches : true));
  useEffect(() => {
    if (typeof window.matchMedia !== 'function') return;
    const media = window.matchMedia(query);
    const update = () => setMatches(media.matches);
    update();
    media.addEventListener?.('change', update);
    return () => media.removeEventListener?.('change', update);
  }, []);
  return matches;
}

function Section({ title, hint, children }: { title: string; hint?: string; children: React.ReactNode }) {
  return (
    <section className="rounded-xl border border-line bg-paper p-5">
      <h2 className="text-base font-semibold text-ink">{title}</h2>
      {hint ? <p className="mt-1 text-sm text-ink-muted">{hint}</p> : null}
      <div className="mt-4 space-y-4">{children}</div>
    </section>
  );
}

function FontSelect({ id, label, value, onChange }: { id: string; label: string; value: WebsiteFont; onChange: (font: WebsiteFont) => void }) {
  return (
    <div className="min-w-0 flex-1">
      <label className="mb-1.5 block text-sm font-medium text-ink" htmlFor={id}>
        {label}
      </label>
      <select
        className="h-11 w-full rounded-lg border border-line-strong bg-paper px-3 text-base text-ink focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 sm:h-10 sm:text-sm"
        id={id}
        onChange={(event) => onChange(event.target.value as WebsiteFont)}
        value={value}
      >
        {WEBSITE_FONTS.map((font) => (
          <option key={font.value} value={font.value}>
            {font.label}
          </option>
        ))}
      </select>
    </div>
  );
}

/** Owners and managers only, as the API is; anyone else who types the address is sent to the dashboard (as Billing does). */
export function WebsitePage() {
  const role = String(useWorkspaceStore((state) => state.currentUser?.role) || '').toLowerCase();
  if (role !== 'owner' && role !== 'manager') return <Navigate to="/dashboard" replace />;
  return <WebsitePageContent />;
}

function WebsitePageContent() {
  const website = useWebsiteDraft();
  const { draft } = website;
  const inDataRouter = useContext(UNSAFE_DataRouterContext) !== null;
  // What the owner is typing in the colour box, or null while the box simply shows the draft colour (so it is never empty on first paint).
  const [typedHex, setTypedHex] = useState<string | null>(null);
  const hexText = typedHex ?? draft?.accent ?? '';
  const isDesktop = useIsDesktop();
  // Wide screens: Reset and Save sit in the top bar (see Topbar), once it has rendered.
  const [actionsSlot, setActionsSlot] = useState<HTMLElement | null>(null);
  useEffect(() => setActionsSlot(document.getElementById('topbar-actions')), []);
  const [previewOpen, setPreviewOpen] = useState(false);

  // The text box follows the saved or reset colour; a half-typed value is never overwritten (it is not a valid colour yet).
  useEffect(() => {
    setTypedHex(null);
  }, [draft?.accent]);

  // The browser's own "leave this page?" box for a reload or closing the tab.
  useEffect(() => {
    if (!website.dirty) return;
    const warn = (event: BeforeUnloadEvent) => {
      event.preventDefault();
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [website.dirty]);

  if (website.loadError) {
    return (
      <div className="flex flex-col items-start gap-3 p-6" role="alert">
        <p className="text-sm text-danger">Could not load your website settings.</p>
        <Button onClick={website.retry} type="button" variant="outline">
          Try again
        </Button>
      </div>
    );
  }
  if (website.isLoading || !draft) {
    return <WebsiteSkeleton />;
  }

  const hexValid = HEX.test(hexText);

  const setColour = (value: string) => {
    setTypedHex(value);
    if (HEX.test(value)) website.setField('accent', value.toLowerCase());
  };

  const actions = (
    <>
      <Button onClick={website.reset} type="button" variant="outline">
        Reset to defaults
      </Button>
      {!isDesktop ? (
        <Button onClick={() => setPreviewOpen(true)} type="button" variant="outline">
          Preview Website
        </Button>
      ) : null}
      <Button disabled={!website.dirty || !hexValid || website.saving} onClick={() => void website.save()} type="button">
        {website.saving ? 'Saving…' : 'Save Changes'}
      </Button>
    </>
  );

  return (
    <div className="mx-auto w-full max-w-6xl p-4 sm:p-6">
      {inDataRouter ? <LeaveGuard when={website.dirty} /> : null}
      <div className="mb-4 space-y-3 empty:hidden"><ModuleLockNotice feature="public_storefront" /><ModuleLockNotice feature="web_ordering" /></div>

      {isDesktop && actionsSlot ? (
        createPortal(actions, actionsSlot)
      ) : (
        <div className="mb-5 flex flex-wrap items-center justify-end gap-2">{actions}</div>
      )}
      {website.error ? (
        <p className="mb-4 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger" role="alert">
          {website.error}
        </p>
      ) : null}

      <div className="grid gap-4 lg:grid-cols-12">
      <div className="space-y-5 lg:col-span-8">
        <Section title="Brand appearance">
          <div>
            <p className="mb-1.5 text-sm font-medium text-ink">Brand colour</p>
            <div className="flex flex-wrap items-center gap-2">
              {SWATCHES.map((swatch) => (
                <button
                  aria-label={`Use ${swatch}`}
                  aria-pressed={draft.accent === swatch}
                  className="size-8 rounded-full border border-line-strong ring-offset-2 aria-pressed:ring-2 aria-pressed:ring-ink"
                  key={swatch}
                  onClick={() => setColour(swatch)}
                  style={{ backgroundColor: swatch }}
                  type="button"
                />
              ))}
              <input
                aria-label="Pick a brand colour"
                className="size-9 cursor-pointer rounded-md border border-line-strong bg-paper p-0.5"
                onChange={(event) => setColour(event.target.value)}
                type="color"
                value={HEX.test(draft.accent) ? draft.accent : '#15803d'}
              />
              <Input
                aria-invalid={!hexValid}
                aria-label="Brand colour (hex)"
                className="w-32"
                maxLength={7}
                onChange={(event) => setColour(event.target.value)}
                value={hexText}
              />
            </div>
            {!hexValid ? <p className="mt-1.5 text-sm text-danger">Use a colour like #15803d.</p> : null}
            <p className="mt-1.5 text-xs text-ink-muted">Very light colours are darkened automatically on your menu so text stays readable.</p>
          </div>
          <div className="flex flex-wrap gap-4">
            <FontSelect id="heading-font" label="Heading font" onChange={(font) => website.setField('headingFont', font)} value={draft.headingFont} />
            <FontSelect id="body-font" label="Body font" onChange={(font) => website.setField('bodyFont', font)} value={draft.bodyFont} />
          </div>
        </Section>

        <Section title="Slider banners" hint="Pictures that slide across the top of your menu.">
          <BannerList banners={draft.banners} onMove={website.moveBanner} onRemove={website.removeBanner} onUpload={website.addBanner} />
        </Section>

        <Section title="Announcement bar" hint="A short message at the top of your menu, like “Free delivery over Rs. 1,500”.">
          <div className="flex items-center gap-3">
            <Switch
              aria-label="Show announcement bar"
              checked={draft.announcement.enabled}
              onCheckedChange={(enabled) => website.setField('announcement', { ...draft.announcement, enabled })}
            />
            <span className="text-sm text-ink">{draft.announcement.enabled ? 'Shown on your menu' : 'Hidden'}</span>
          </div>
          <div>
            <label className="mb-1.5 block text-sm font-medium text-ink" htmlFor="announcement-text">
              Announcement text
            </label>
            <Input
              id="announcement-text"
              onChange={(event) => website.setField('announcement', { ...draft.announcement, text: event.target.value.slice(0, MAX_ANNOUNCEMENT) })}
              placeholder="e.g. Free delivery over Rs. 1,500"
              value={draft.announcement.text}
            />
            <p className="mt-1 text-right text-xs text-ink-muted">
              {draft.announcement.text.length}/{MAX_ANNOUNCEMENT}
            </p>
          </div>
        </Section>
      </div>

      {isDesktop ? (
        <aside className="hidden lg:col-span-4 lg:block">
          <div className="sticky top-[4.5rem]">
            <PhonePreview coverFallback={website.coverFallback} draft={draft} storefrontUrl={website.storefrontUrl} />
          </div>
        </aside>
      ) : null}
      </div>

      {!isDesktop && previewOpen ? (
        <div className="fixed inset-0 z-50 flex flex-col bg-counter p-3">
          <div className="mb-2 flex justify-end">
            <Button aria-label="Close preview" onClick={() => setPreviewOpen(false)} size="icon" type="button" variant="outline">
              <X aria-hidden="true" className="size-4" />
            </Button>
          </div>
          <div className="min-h-0 flex-1">
            <PhonePreview coverFallback={website.coverFallback} draft={draft} fill storefrontUrl={website.storefrontUrl} />
          </div>
        </div>
      ) : null}
    </div>
  );
}
