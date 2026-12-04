// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { BroadcastPage } from '../features/broadcast/BroadcastPage';
import { KnowledgePage } from '../features/knowledge/KnowledgePage';
import { PremiumLockedScreen } from '../components/shared/PremiumFeatureGuard';
import { broadcastsApi } from '../api/broadcasts.api';
import { useWorkspaceStore, defaultWorkspace } from '../store/workspace.store';

const knowledge = vi.hoisted(() => ({ value: {} as Record<string, unknown> }));
vi.mock('../hooks/useKnowledge', () => ({ useKnowledge: () => knowledge.value }));
vi.mock('../features/settings/components/DeliveryZonesManager', () => ({ DeliveryZonesManager: () => <div>delivery zones</div> }));
vi.mock('../api/workspace.api', () => ({
  workspaceApi: { getWorkspace: vi.fn(() => new Promise(() => {})), updateWorkspace: vi.fn() },
}));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const baseKnowledge = (over: Record<string, unknown> = {}) => ({
  faqs: [], createFAQ: vi.fn(), updateFAQ: vi.fn(), deleteFAQ: vi.fn(), sources: [], syncWebsite: vi.fn(), isSyncingWebsite: false,
  resyncSource: vi.fn(), deleteSource: vi.fn(), faqsError: null, sourcesError: null, isLoadingFaqs: false, isLoadingSources: false, ...over,
});

const renderWith = (ui: React.ReactElement) => {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>);
};

beforeEach(() => {
  useWorkspaceStore.setState({
    currentWorkspace: { ...defaultWorkspace, id: 'biz_k', name: 'Burger Barn', vertical: 'restaurant', city: 'Hyderabad', area: 'Latifabad', deliveryFee: 150, minOrder: 500 },
    currentUser: { ...useWorkspaceStore.getState().currentUser, role: 'owner' },
  });
  knowledge.value = baseKnowledge();
});
afterEach(() => cleanup());

describe('Broadcast', () => {
  it('never invents audience sizes or a sent confirmation and cannot send', async () => {
    const create = vi.spyOn(broadcastsApi, 'createCampaign');
    renderWith(<BroadcastPage />);
    expect(screen.getByTestId('broadcast-unavailable').textContent).toContain('Nothing is sent and nothing is charged.');
    const send = screen.getByRole('button', { name: 'Send broadcast' }) as HTMLButtonElement;
    expect(send.disabled).toBe(true);
    fireEvent.click(send);
    expect(create).not.toHaveBeenCalled();
    expect(document.body.textContent).not.toMatch(/\d+ recipients/);
    expect(document.body.textContent).not.toMatch(/\p{Extended_Pictographic}/u);
    expect(await screen.findByTestId('broadcast-history-empty')).toBeTruthy();
  });

  it('previews the message with the customer name filled in', () => {
    renderWith(<BroadcastPage />);
    fireEvent.change(screen.getByLabelText('Message'), { target: { value: 'Salam {{customer_name}}' } });
    expect(screen.getByTestId('broadcast-preview').textContent).toBe('Salam Bilawal');
    expect(screen.getAllByRole('radio')).toHaveLength(4);
  });

  it('shows the coming-soon lock as one flat surface without an icon chip', () => {
    render(<PremiumLockedScreen feature="broadcast" lock="unavailable" />);
    const panel = screen.getByTestId('premium-locked');
    expect(within(panel).getByRole('heading', { name: 'Broadcast is coming soon' })).toBeTruthy();
    expect(panel.querySelector('.rounded-full')).toBeNull();
    expect(panel.className).not.toMatch(/shadow|slate-/);
  });
});

describe('Knowledge', () => {
  it('does not repeat the delivery zones (they live in Settings) and points there instead', () => {
    renderWith(<KnowledgePage />);

    expect(screen.queryByText('delivery zones')).toBeNull();
  });

  it('lists business details in sentence case with honest "Not set" values', () => {
    renderWith(<KnowledgePage />);
    expect(screen.getByRole('heading', { level: 1, name: 'Knowledge' })).toBeTruthy();
    const business = screen.getByRole('region', { name: 'Business details' });
    expect(within(business).getByText('Delivery fee').nextElementSibling?.textContent).toBe('PKR 150 · minimum order PKR 500');
    expect(within(business).getByText('Email').nextElementSibling?.textContent).toBe('Not set');
    expect(within(business).getByRole('button', { name: 'Change in Settings' })).toBeTruthy();
    expect(document.body.querySelector('.uppercase, .tracking-wider')).toBeNull();
  });

  it('explains empty FAQs and web page instead of showing blank boxes', () => {
    renderWith(<KnowledgePage />);
    expect(screen.getByTestId('knowledge-faqs-empty').textContent).toContain('No FAQs yet.');
    expect(screen.getByTestId('knowledge-sources-empty').textContent).toBe('No web page added yet.');
  });

  it('names every FAQ action after its question and keeps them 44px', () => {
    knowledge.value = baseKnowledge({ faqs: [{ id: 'f1', category: 'Delivery', question: 'Do you deliver to Qasimabad?', answer: 'Yes, PKR 120.', isActive: true }] });
    renderWith(<KnowledgePage />);
    const edit = screen.getByRole('button', { name: 'Edit FAQ: Do you deliver to Qasimabad?' });
    const del = screen.getByRole('button', { name: 'Delete FAQ: Do you deliver to Qasimabad?' });
    expect(edit.className).toContain('h-11');
    expect(del.className).toContain('w-11');
    fireEvent.click(edit);
    expect((screen.getByLabelText('Question (required)') as HTMLInputElement).value).toBe('Do you deliver to Qasimabad?');
    expect(screen.getByLabelText('The assistant may use this answer')).toBeTruthy();
  });

  it('hides FAQ actions for staff who cannot change them', () => {
    useWorkspaceStore.setState({ currentUser: { ...useWorkspaceStore.getState().currentUser, role: 'operator' } });
    knowledge.value = baseKnowledge({ faqs: [{ id: 'f1', category: 'General', question: 'Halal?', answer: 'Yes.', isActive: false }] });
    renderWith(<KnowledgePage />);
    expect(screen.queryByRole('button', { name: /FAQ: Halal/ })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Add FAQ' })).toBeNull();
    expect(screen.getByText('Hidden from the assistant')).toBeTruthy();
  });
});
