import { describe, expect, it } from 'vitest';
import { shouldPollKnowledgeSources } from '../hooks/useKnowledge';

describe('Knowledge Phase 2A polling truth', () => {
  it('does not poll for a legacy pending row without pending generation work', () => {
    expect(shouldPollKnowledgeSources([{ id: 'stale', name: 'Old page', type: 'website', status: 'pending', indexing_status: 'idle' }])).toBe(false);
  });

  it('polls for genuine pending or processing work', () => {
    expect(shouldPollKnowledgeSources([{ id: 'pending', name: 'Page', type: 'website', indexing_status: 'pending' }])).toBe(true);
    expect(shouldPollKnowledgeSources([{ id: 'processing', name: 'Page', type: 'website', indexing_status: 'processing' }])).toBe(true);
  });

  it('does not poll failed or idle sources', () => {
    expect(shouldPollKnowledgeSources([
      { id: 'failed', name: 'Page', type: 'website', indexing_status: 'failed' },
      { id: 'idle', name: 'Manual', type: 'manual', indexing_status: 'idle' },
    ])).toBe(false);
  });

  it('does not poll a source that still serves its previous generation after failure', () => {
    expect(shouldPollKnowledgeSources([
      { id: 'failed-reindex', name: 'Page', type: 'website', serving_status: 'ready', indexing_status: 'failed' },
    ])).toBe(false);
  });
});
