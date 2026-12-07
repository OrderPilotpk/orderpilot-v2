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

  /** Uploads a banner right away and adds it to the draft; it is part of the saved list only after Save. */
  const addBanner = useCallback(async (file: File) => {
    const banner = await websiteApi.uploadBanner(file);
    setDraft((current) => (current ? { ...current, banners: [...current.banners, banner] } : current));
  }, []);

  /** Only the draft changes; the file is deleted by the server when the list is saved without it. */
  const removeBanner = useCallback((id: string) => {
    setDraft((current) => (current ? { ...current, banners: current.banners.filter((banner) => banner.id !== id) } : current));
  }, []);

  const moveBanner = useCallback((from: number, to: number) => {
    setDraft((current) => {
      if (!current || to < 0 || to >= current.banners.length || from === to) return current;
      const banners = [...current.banners];
      const [moved] = banners.splice(from, 1);
      banners.splice(to, 0, moved);
      return { ...current, banners };
    });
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
    coverFallback: server?.coverFallback ?? [],
    isLoading: query.isLoading || (!draft && !query.isError),
    loadError: query.isError,
    dirty,
    saving,
    error,
    setField,
    addBanner,
    removeBanner,
    moveBanner,
    reset,
    save,
  };
}
