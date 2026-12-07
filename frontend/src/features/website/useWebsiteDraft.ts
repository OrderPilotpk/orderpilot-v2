import { useCallback, useEffect, useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { websiteApi, type WebsiteDraft, type WebsiteSettingsResponse } from '../../api/website.api';

/** Banners are compared by id: their address never changes for a given id. */
function signature(draft: WebsiteDraft): string {
  return JSON.stringify({ ...draft, banners: draft.banners.map((banner) => banner.id) });
}

/**
 * The Website tab's form state: what the owner is editing (`draft`), what is saved (`saved`), and the actions.
 * Nothing reaches the storefront until `save()`.
 */
export function useWebsiteDraft() {
  const query = useQuery({ queryKey: ['website-settings'], queryFn: websiteApi.get, staleTime: 0 });
  const [server, setServer] = useState<WebsiteSettingsResponse | null>(null);
  const [draft, setDraft] = useState<WebsiteDraft | null>(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (query.data && !server) {
      setServer(query.data);
      setDraft(query.data.settings);
    }
  }, [query.data, server]);

  const dirty = useMemo(() => Boolean(draft && server && signature(draft) !== signature(server.settings)), [draft, server]);

  const setField = useCallback(<K extends keyof WebsiteDraft>(key: K, value: WebsiteDraft[K]) => {
    setDraft((current) => (current ? { ...current, [key]: value } : current));
  }, []);

  /** Puts the defaults in the form. They only reach the storefront after Save. */
  const reset = useCallback(() => {
    if (server) setDraft(server.defaults);
  }, [server]);

  const save = useCallback(async () => {
    if (!draft) return;
    setSaving(true);
    setError(null);
    try {
      const response = await websiteApi.save(draft);
      setServer(response);
      setDraft(response.settings);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Could not save your changes. Please try again.');
    } finally {
      setSaving(false);
    }
  }, [draft]);

  return {
    draft,
    saved: server?.settings ?? null,
    storefrontUrl: server?.storefrontUrl ?? null,
    isLoading: query.isLoading || (!draft && !query.isError),
    loadError: query.isError,
    dirty,
    saving,
    error,
    setField,
    reset,
    save,
  };
}
