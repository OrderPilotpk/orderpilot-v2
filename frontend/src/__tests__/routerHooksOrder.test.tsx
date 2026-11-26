// @vitest-environment jsdom
import React from 'react';
import { describe, it, expect, afterEach, vi } from 'vitest';
import { render, cleanup, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { CapabilityGuard } from '../app/router';
import { useWorkspaceStore } from '../store/workspace.store';

// QUA-008: the login redirect depends on a localStorage flag; hooks must run before it on every render, or React
// throws "Rendered more hooks than during the previous render" when the flag flips while the guard stays mounted.
afterEach(() => {
  cleanup();
  localStorage.clear();
  vi.restoreAllMocks();
});

function tree() {
  return (
    <MemoryRouter>
      <CapabilityGuard requiredCapability="orders">
        <div>guarded content</div>
      </CapabilityGuard>
    </MemoryRouter>
  );
}

describe('router guards keep the same hook order when the session flag flips', () => {
  it('does not throw when the flag is set between renders and removed again', () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    useWorkspaceStore.getState().setWorkspace({ id: 'b1', vertical: 'restaurant' } as never);

    // Flag absent: the guard redirects (and renders nothing of its own).
    const view = render(tree());
    expect(screen.queryByText('guarded content')).toBeNull();

    // Flag set: the same mounted guard now renders its children.
    localStorage.setItem('orderpilot_session_active', 'true');
    expect(() => view.rerender(tree())).not.toThrow();
    expect(screen.getByText('guarded content')).toBeTruthy();

    // Flag removed again.
    localStorage.removeItem('orderpilot_session_active');
    expect(() => view.rerender(tree())).not.toThrow();
    expect(screen.queryByText('guarded content')).toBeNull();
  });
});
