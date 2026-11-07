// @vitest-environment happy-dom
import { describe, expect, it, vi, afterEach } from 'vitest';
import { render, screen, cleanup, fireEvent, waitFor } from '@testing-library/react';
import { AgentBotCard } from '../features/superadmin/components/AgentBotCard';

const base = { platform_mode: 'opt_in', kernel_available: true, override: null as boolean | null, uses_new_assistant: false };

describe('AgentBotCard', () => {
  afterEach(() => cleanup());

  it('says which assistant answers and what the platform setting is', () => {
    render(<AgentBotCard info={base} onChange={vi.fn()} />);

    expect(screen.getByText('older assistant')).toBeTruthy();
    expect(screen.getByText(/Only restaurants switched on below/)).toBeTruthy();
  });

  it('switches the restaurant on, off, or back to the platform setting', async () => {
    const onChange = vi.fn().mockResolvedValue(undefined);
    render(<AgentBotCard info={base} onChange={onChange} />);

    fireEvent.click(screen.getByText('Always on'));
    await waitFor(() => expect(onChange).toHaveBeenCalledWith(true));

    fireEvent.click(screen.getByText('Always off'));
    await waitFor(() => expect(onChange).toHaveBeenCalledWith(false));
  });

  it('marks the current choice and does not save it again', () => {
    const onChange = vi.fn();
    render(<AgentBotCard info={{ ...base, override: true, uses_new_assistant: true }} onChange={onChange} />);

    expect(screen.getByText('new assistant')).toBeTruthy();
    expect(screen.getByText('Always on').getAttribute('aria-pressed')).toBe('true');
    fireEvent.click(screen.getByText('Always on'));
    expect(onChange).not.toHaveBeenCalled();
  });

  it('warns when the new assistant is not available on the server', () => {
    render(<AgentBotCard info={{ ...base, kernel_available: false }} onChange={vi.fn()} />);

    expect(screen.getByText(/not available on this server/)).toBeTruthy();
  });
});
