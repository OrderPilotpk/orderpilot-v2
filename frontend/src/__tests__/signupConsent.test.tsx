// @vitest-environment happy-dom
import { describe, expect, it, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { SignupPage } from '../features/auth/SignupPage';
import { useWorkspaceStore } from '../store/workspace.store';

describe('SignupPage Terms & Privacy Explicit Consent (SIGN-07)', () => {
  beforeEach(() => {
    useWorkspaceStore.setState({
      currentUser: undefined,
      currentWorkspace: undefined,
    });
  });

  afterEach(() => {
    cleanup();
  });

  it('renders Terms checkbox initially unchecked', () => {
    const { container } = render(
      <MemoryRouter>
        <SignupPage />
      </MemoryRouter>
    );

    const termsCheckbox = container.querySelector('#terms') as HTMLInputElement;
    expect(termsCheckbox).toBeTruthy();
    expect(termsCheckbox.checked).toBe(false);
  });

  it('blocks Step 1 progression when terms consent is unchecked and shows validation error', async () => {
    const { container } = render(
      <MemoryRouter>
        <SignupPage />
      </MemoryRouter>
    );

    // Fill all required fields except terms
    fireEvent.change(container.querySelector('#businessName')!, {
      target: { value: 'Burger House Latifabad' },
    });
    fireEvent.change(container.querySelector('#phone')!, {
      target: { value: '3001234567' },
    });
    fireEvent.change(container.querySelector('#email')!, {
      target: { value: 'owner@burgerhouse.pk' },
    });
    fireEvent.change(container.querySelector('#address')!, {
      target: { value: 'House 12, Latifabad Unit 7, Hyderabad' },
    });
    fireEvent.change(container.querySelector('#name')!, {
      target: { value: 'Ali Raza' },
    });
    fireEvent.change(container.querySelector('#password')!, {
      target: { value: 'Password123!' },
    });

    const termsCheckbox = container.querySelector('#terms') as HTMLInputElement;
    expect(termsCheckbox.checked).toBe(false);

    // Attempt to advance to Step 2
    fireEvent.click(screen.getByRole('button', { name: /Next Step: Operational Setup/i }));

    // Expect validation error message to be displayed and progression blocked
    await waitFor(() => {
      expect(screen.getByText('You must agree to the Terms of Service')).toBeTruthy();
    });
    expect(screen.queryByText(/Fulfillment & Plan Selection/i)).toBeNull();
    expect(screen.getByRole('button', { name: /Next Step: Operational Setup/i })).toBeTruthy();
  });

  it('permits progression to Step 2 when terms consent is checked and other fields are valid', async () => {
    const { container } = render(
      <MemoryRouter>
        <SignupPage />
      </MemoryRouter>
    );

    // Fill valid required fields
    fireEvent.change(container.querySelector('#businessName')!, {
      target: { value: 'Burger House Latifabad' },
    });
    fireEvent.change(container.querySelector('#phone')!, {
      target: { value: '3001234567' },
    });
    fireEvent.change(container.querySelector('#email')!, {
      target: { value: 'owner@burgerhouse.pk' },
    });
    fireEvent.change(container.querySelector('#address')!, {
      target: { value: 'House 12, Latifabad Unit 7, Hyderabad' },
    });
    fireEvent.change(container.querySelector('#name')!, {
      target: { value: 'Ali Raza' },
    });
    fireEvent.change(container.querySelector('#password')!, {
      target: { value: 'Password123!' },
    });

    const termsCheckbox = container.querySelector('#terms') as HTMLInputElement;

    // Check consent
    fireEvent.click(termsCheckbox);
    expect(termsCheckbox.checked).toBe(true);

    // Advance to Step 2
    fireEvent.click(screen.getByRole('button', { name: /Next Step: Operational Setup/i }));

    // Progression succeeded to Step 2
    await waitFor(() => {
      expect(screen.getByText('Fulfillment & Plan Selection')).toBeTruthy();
    });
  });

  it('prevents progression if terms consent is unchecked again after previously being checked', async () => {
    const { container } = render(
      <MemoryRouter>
        <SignupPage />
      </MemoryRouter>
    );

    // Fill valid required fields
    fireEvent.change(container.querySelector('#businessName')!, {
      target: { value: 'Burger House Latifabad' },
    });
    fireEvent.change(container.querySelector('#phone')!, {
      target: { value: '3001234567' },
    });
    fireEvent.change(container.querySelector('#email')!, {
      target: { value: 'owner@burgerhouse.pk' },
    });
    fireEvent.change(container.querySelector('#address')!, {
      target: { value: 'House 12, Latifabad Unit 7, Hyderabad' },
    });
    fireEvent.change(container.querySelector('#name')!, {
      target: { value: 'Ali Raza' },
    });
    fireEvent.change(container.querySelector('#password')!, {
      target: { value: 'Password123!' },
    });

    const termsCheckbox = container.querySelector('#terms') as HTMLInputElement;

    // Check, then uncheck consent
    fireEvent.click(termsCheckbox);
    expect(termsCheckbox.checked).toBe(true);

    fireEvent.click(termsCheckbox);
    expect(termsCheckbox.checked).toBe(false);

    // Attempt to advance
    fireEvent.click(screen.getByRole('button', { name: /Next Step: Operational Setup/i }));

    await waitFor(() => {
      expect(screen.getByText('You must agree to the Terms of Service')).toBeTruthy();
    });
    expect(screen.queryByText(/Fulfillment & Plan Selection/i)).toBeNull();
  });
});
