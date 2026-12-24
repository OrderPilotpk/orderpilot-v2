// @vitest-environment jsdom
import { describe, it, expect, vi, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { DeleteBusinessModal } from '../features/superadmin/modals/DeleteBusinessModal';

afterEach(cleanup);
const business = { id: 'b1', name: 'Test Diner' };

function fill(label: RegExp | string, value: string) {
  fireEvent.change(screen.getByLabelText(label) as HTMLInputElement, { target: { value } });
}

describe('purge needs a fresh authenticator code', () => {
  it('keeps Purge disabled until a code is typed and passes it to onConfirm', async () => {
    const onConfirm = vi.fn().mockResolvedValue(undefined);
    render(<DeleteBusinessModal business={business} mode="purge" isOpen onClose={() => {}} onConfirm={onConfirm} />);

    fireEvent.change(screen.getByPlaceholderText('Test Diner'), { target: { value: 'Test Diner' } });
    fireEvent.change(screen.getByPlaceholderText('delete permanently'), { target: { value: 'delete permanently' } });
    fireEvent.change(screen.getByPlaceholderText('Why is this business being purged?'), { target: { value: 'closure requested, ticket 1' } });

    const submit = screen.getByRole('button', { name: 'Purge Permanently' });
    expect((submit as HTMLButtonElement).disabled).toBe(true);

    fill(/Authenticator code/, '123456');
    expect((submit as HTMLButtonElement).disabled).toBe(false);
    fireEvent.click(submit);
    await waitFor(() => expect(onConfirm).toHaveBeenCalledWith('b1', 'closure requested, ticket 1', '123456'));
  });

  it('archive does not ask for a code', () => {
    render(<DeleteBusinessModal business={business} mode="archive" isOpen onClose={() => {}} onConfirm={vi.fn()} />);
    expect(screen.queryByLabelText(/Authenticator code/)).toBeNull();
  });
});
