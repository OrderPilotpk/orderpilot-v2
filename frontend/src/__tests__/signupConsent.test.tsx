// @vitest-environment happy-dom
import { describe, expect, it, beforeEach, afterEach, vi } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';

const signup = vi.fn();
vi.mock('../api/auth.api', () => ({
  authApi: {
    signup: (...args: unknown[]) => signup(...args),
    resendVerification: vi.fn(),
  },
}));

import { SignupPage } from '../features/auth/SignupPage';
import { useWorkspaceStore } from '../store/workspace.store';

function fillValidForm(container: HTMLElement) {
  fireEvent.change(container.querySelector('#businessName')!, { target: { value: 'Burger House Latifabad' } });
  fireEvent.change(container.querySelector('#phone')!, { target: { value: '3001234567' } });
  fireEvent.change(container.querySelector('#email')!, { target: { value: 'owner@burgerhouse.pk' } });
  fireEvent.change(container.querySelector('#address')!, { target: { value: 'House 12, Latifabad Unit 7, Hyderabad' } });
  fireEvent.change(container.querySelector('#name')!, { target: { value: 'Ali Raza' } });
  fireEvent.change(container.querySelector('#password')!, { target: { value: 'Password123!' } });
}

const submitButton = () => screen.getByRole('button', { name: /Start Free Trial/i });

function renderSignup() {
  return render(
    <MemoryRouter>
      <SignupPage />
    </MemoryRouter>
  );
}

describe('SignupPage: one short form, free trial, explicit consent', () => {
  beforeEach(() => {
    signup.mockReset().mockResolvedValue({ approval_pending: true });
    useWorkspaceStore.setState({ currentUser: undefined, currentWorkspace: undefined });
  });

  afterEach(() => cleanup());

  it('renders the Terms checkbox initially unchecked', () => {
    const { container } = renderSignup();

    const termsCheckbox = container.querySelector('#terms') as HTMLInputElement;
    expect(termsCheckbox).toBeTruthy();
    expect(termsCheckbox.checked).toBe(false);
  });

  it('does not submit and shows the error while the Terms are not accepted', async () => {
    const { container } = renderSignup();
    fillValidForm(container);

    fireEvent.click(submitButton());

    await waitFor(() => {
      expect(screen.getByText('You must agree to the Terms of Service')).toBeTruthy();
    });
    expect(signup).not.toHaveBeenCalled();
  });

  it('does not submit again after the Terms are accepted and then unchecked', async () => {
    const { container } = renderSignup();
    fillValidForm(container);
    const terms = container.querySelector('#terms') as HTMLInputElement;

    fireEvent.click(terms);
    expect(terms.checked).toBe(true);
    fireEvent.click(terms);
    expect(terms.checked).toBe(false);
    fireEvent.click(submitButton());

    await waitFor(() => {
      expect(screen.getByText('You must agree to the Terms of Service')).toBeTruthy();
    });
    expect(signup).not.toHaveBeenCalled();
  });

  it('shows no plan prices, only a free trial', () => {
    renderSignup();

    expect(screen.queryByText(/Rs\.\s?9,999/)).toBeNull();
    expect(screen.queryByText(/Starter Plan/i)).toBeNull();
    expect(screen.queryByText(/Business Plan/i)).toBeNull();
    expect(screen.getAllByText(/free trial/i).length).toBeGreaterThan(0);
  });

  it('asks only the essential questions: no cuisine, prep time, timezone or currency', () => {
    const { container } = renderSignup();

    for (const id of ['businessName', 'phone', 'email', 'address', 'city', 'name', 'password']) {
      expect(container.querySelector(`#${id}`), id).toBeTruthy();
    }
    expect(screen.queryByText(/CUISINE/i)).toBeNull();
    expect(screen.queryByText(/TIMEZONE/i)).toBeNull();
    expect(screen.queryByText(/CURRENCY/i)).toBeNull();
    expect(screen.queryByText(/Prep/i)).toBeNull();
  });

  it('sends the weekly schedule with a day switched off, and nothing about plans', async () => {
    const { container } = renderSignup();
    fillValidForm(container);
    fireEvent.change(container.querySelector('#city')!, { target: { value: 'Hyderabad' } });
    fireEvent.click(screen.getByRole('switch', { name: 'Open on Friday' }));
    fireEvent.click(container.querySelector('#terms')!);

    fireEvent.click(submitButton());

    await waitFor(() => expect(signup).toHaveBeenCalledTimes(1));
    const payload = signup.mock.calls[0][0];
    expect(payload.business_name).toBe('Burger House Latifabad');
    expect(payload.city).toBe('Hyderabad');
    expect(payload.requested_plan).toBeUndefined();
    expect(payload.timezone).toBeUndefined();
    expect(payload.cuisine).toBeUndefined();
    expect(payload.hours).toHaveLength(7);
    expect(payload.hours.find((d: any) => d.day_of_week === 5).is_closed).toBe(true);
    expect(payload.hours.find((d: any) => d.day_of_week === 1)).toMatchObject({ is_closed: false, open_time: '12:00:00', close_time: '00:00:00' });
  });

  it('will not submit a week with every day closed', async () => {
    const { container } = renderSignup();
    fillValidForm(container);
    fireEvent.click(container.querySelector('#terms')!);
    for (const day of ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']) {
      fireEvent.click(screen.getByRole('switch', { name: `Open on ${day}` }));
    }

    expect(screen.getAllByText(/Choose at least one day/i).length).toBeGreaterThan(0);
    fireEvent.click(submitButton());

    await waitFor(() => expect(screen.getAllByText(/Choose at least one day/i).length).toBeGreaterThan(0));
    expect(signup).not.toHaveBeenCalled();
  });

  it('after a successful request tells the owner the free trial starts on approval', async () => {
    const { container } = renderSignup();
    fillValidForm(container);
    fireEvent.click(container.querySelector('#terms')!);

    fireEvent.click(submitButton());

    await waitFor(() => expect(screen.getByText(/Registration Received/i)).toBeTruthy());
    expect(screen.getByText(/free trial/i)).toBeTruthy();
    expect(screen.queryByText(/3-Day/i)).toBeNull();
  });
});
