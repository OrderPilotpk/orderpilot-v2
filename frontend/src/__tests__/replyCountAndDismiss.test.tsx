// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';

const mocks = vi.hoisted(() => ({ conversations: [] as any[] }));
vi.mock('../hooks/useInbox', () => ({ useInbox: () => ({ conversations: mocks.conversations }) }));

import { Sidebar } from '../components/layout/Sidebar';
import { dismissChatKeys, useDismissedChats } from '../features/alerts/dismissedChats';
import { buildHomeActions } from '../features/dashboard/homeModel';
import { useWorkspaceStore } from '../store/workspace.store';

const NOW = Date.parse('2026-12-04T15:00:00Z');
const replied = (id: string, over: Record<string, unknown> = {}) => ({
  id, customerName: `Customer ${id}`, handlingMode: 'human', aiStatus: 'normal', unreadCount: 1,
  humanLastActivityAt: '2026-12-04T14:59:00Z', lastMessageAt: `2026-12-04T14:59:3${id}Z`, ...over,
});

beforeEach(() => {
  sessionStorage.clear();
  useWorkspaceStore.setState({
    currentWorkspace: { id: 'b1', name: 'Halal Meat', vertical: 'restaurant', whatsappConnected: true } as any,
    currentUser: { id: 'u1', name: 'Ebad', role: 'owner' } as any,
    businesses: [{ id: 'b1', role: 'owner' } as any],
  } as any);
});
afterEach(() => cleanup());

describe('sidebar: WhatsApp shows how many customers replied in a chat the team took over', () => {
  const inboxEntry = () => screen.getAllByRole('link').find((a) => a.getAttribute('href') === '/inbox')!;

  it('a number, not the connection dot, while customers are waiting for the team', () => {
    mocks.conversations = [replied('1'), replied('2')];
    render(<MemoryRouter><Sidebar /></MemoryRouter>);

    expect(within(inboxEntry()).getByLabelText('2 customers have replied in a chat you took over').textContent).toBe('2');
    expect(within(inboxEntry()).queryByLabelText('WhatsApp connected')).toBeNull();
  });

  it('says 1 for one customer', () => {
    mocks.conversations = [replied('1')];
    render(<MemoryRouter><Sidebar /></MemoryRouter>);

    expect(within(inboxEntry()).getByLabelText('1 customer has replied in a chat you took over').textContent).toBe('1');
  });

  it('shows the connection dot as before when nobody has replied, or the assistant has the chat', () => {
    mocks.conversations = [replied('1', { unreadCount: 0 }), replied('2', { handlingMode: 'ai' })];
    render(<MemoryRouter><Sidebar /></MemoryRouter>);

    expect(within(inboxEntry()).getByLabelText('WhatsApp connected')).toBeTruthy();
  });
});

describe('home list: a chat row can be dismissed, and that clears the same alert everywhere', () => {
  it('the reply row carries the key that dismisses it, and is gone once that key is dismissed', () => {
    const chats = [replied('1')];
    const [row] = buildHomeActions([], chats, true, NOW);

    expect(row.id).toBe('chat-replies');
    expect(row.dismissKeys).toHaveLength(1);
    expect(buildHomeActions([], chats, true, NOW, new Set(row.dismissKeys))).toEqual([]);
  });

  it('a new message after the dismissal brings the row back', () => {
    const [row] = buildHomeActions([], [replied('1')], true, NOW);
    const later = replied('1', { unreadCount: 2, lastMessageAt: '2026-12-04T14:59:50Z' });

    expect(buildHomeActions([], [later], true, NOW, new Set(row.dismissKeys)).map((a) => a.id)).toEqual(['chat-replies']);
  });

  it('waiting and quiet-chat rows can be dismissed too; orders and payments cannot', () => {
    const waiting = replied('1', { aiStatus: 'needs_attention', unreadCount: 0 });
    const quiet = replied('2', { unreadCount: 0, humanLastActivityAt: '2026-12-04T14:00:00Z' });
    const rows = buildHomeActions([], [waiting, quiet], true, NOW);

    expect(rows.map((r) => [r.id, r.dismissKeys?.length])).toEqual([['chats', 1], ['quiet-chats', 1]]);
    expect(buildHomeActions([], [waiting, quiet], true, NOW, new Set(rows.flatMap((r) => r.dismissKeys ?? [])))).toEqual([]);
  });

  it('a dismissal is shared: the hook sees what another part of the page dismissed', () => {
    function Probe() {
      return <p data-testid="n">{[...useDismissedChats()].join(',')}</p>;
    }
    render(<Probe />);
    expect(screen.getByTestId('n').textContent).toBe('');

    act(() => dismissChatKeys(['chat-reply:1:x']));

    expect(screen.getByTestId('n').textContent).toBe('chat-reply:1:x');
    expect(sessionStorage.getItem('orderpilot_dismissed_chat_alerts')).toContain('chat-reply:1:x');
  });
});

