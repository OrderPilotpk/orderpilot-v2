// @vitest-environment jsdom
import { Suspense, lazy } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { RouterProvider, createMemoryRouter } from 'react-router-dom';
import { AppErrorPage } from '../app/AppErrorPage';
import { installStaleVersionHandler, isStaleChunkError, pageControls, reloadForNewVersion } from '../lib/staleVersion';

let reload: ReturnType<typeof vi.spyOn>;

beforeEach(() => {
  sessionStorage.clear();
  reload = vi.spyOn(pageControls, 'reload').mockImplementation(() => {});
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe('which errors mean "the page files changed"', () => {
  it.each([
    ['Chrome', new TypeError('Failed to fetch dynamically imported module: https://staging.orderpilot.pk/assets/RestaurantAnalytics-DGjSE7QH.js')],
    ['Firefox (the screen the owner saw)', new TypeError('error loading dynamically imported module: https://staging.orderpilot.pk/assets/RestaurantAnalytics-DGjSE7QH.js')],
    ['Safari', new TypeError('Importing a module script failed.')],
    ['webpack style', Object.assign(new Error('Loading chunk 12 failed.'), { name: 'ChunkLoadError' })],
    ['a plain message', 'error loading dynamically imported module: x'],
  ])('%s', (_name, error) => {
    expect(isStaleChunkError(error)).toBe(true);
  });

  it.each([
    [new TypeError("Cannot read properties of undefined (reading 'name')")],
    [new Error('Network Error')],
    [null],
    [undefined],
    [{ message: 'Order not found' }],
  ])('other errors do not: %s', (error) => {
    expect(isStaleChunkError(error)).toBe(false);
  });
});

describe('reloading for the new version', () => {
  it('reloads, and remembers that it did', () => {
    expect(reloadForNewVersion(1_000_000)).toBe(true);
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('does not reload again within a minute, so a real outage cannot loop', () => {
    reloadForNewVersion(1_000_000);

    expect(reloadForNewVersion(1_030_000)).toBe(false);
    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('reloads again after a minute', () => {
    reloadForNewVersion(1_000_000);

    expect(reloadForNewVersion(1_061_000)).toBe(true);
    expect(reload).toHaveBeenCalledTimes(2);
  });

  it('still reloads once when the browser blocks storage', () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('blocked');
    });

    expect(reloadForNewVersion(5)).toBe(true);
    expect(reload).toHaveBeenCalledTimes(1);
  });
});

describe('the Vite preload error', () => {
  it('reloads the page and stops the error from surfacing', () => {
    const remove = installStaleVersionHandler();
    const event = new Event('vite:preloadError', { cancelable: true });

    window.dispatchEvent(event);

    expect(reload).toHaveBeenCalledTimes(1);
    expect(event.defaultPrevented).toBe(true);
    remove();
  });

  it('after a reload a minute ago the error is left alone so the error page can show', () => {
    const remove = installStaleVersionHandler();
    window.dispatchEvent(new Event('vite:preloadError', { cancelable: true }));
    const second = new Event('vite:preloadError', { cancelable: true });

    window.dispatchEvent(second);

    expect(reload).toHaveBeenCalledTimes(1);
    expect(second.defaultPrevented).toBe(false);
    remove();
  });

  it('stops listening when removed', () => {
    installStaleVersionHandler()();

    window.dispatchEvent(new Event('vite:preloadError', { cancelable: true }));

    expect(reload).not.toHaveBeenCalled();
  });
});

describe('the error page', () => {
  function renderRouteThatFails(failure: Error) {
    const Broken = lazy(() => Promise.reject(failure));
    const router = createMemoryRouter(
      [{ errorElement: <AppErrorPage />, children: [{ path: '/', element: <Suspense fallback={<p>loading</p>}><Broken /></Suspense> }] }],
      { initialEntries: ['/'] }
    );

    return render(<RouterProvider router={router} />);
  }

  it('after a deploy it says a new version is ready and reloads by itself, once', async () => {
    renderRouteThatFails(new TypeError('error loading dynamically imported module: https://staging.orderpilot.pk/assets/RestaurantAnalytics-DGjSE7QH.js'));

    expect(await screen.findByText('A new version of OrderPilot is ready')).toBeTruthy();
    await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
    expect(screen.queryByText('Unexpected Application Error!')).toBeNull();
    expect(screen.queryByText('Go to the start')).toBeNull();
  });

  it('keeps a Reload button for when the automatic reload was already used', async () => {
    reloadForNewVersion();
    reload.mockClear();
    renderRouteThatFails(new TypeError('Failed to fetch dynamically imported module: x'));

    fireEvent.click(await screen.findByRole('button', { name: 'Reload page' }));

    expect(reload).toHaveBeenCalledTimes(1);
  });

  it('any other crash gets a plain message with Reload and Go to the start, and does not reload by itself', async () => {
    renderRouteThatFails(new Error("Cannot read properties of undefined (reading 'name')"));

    expect(await screen.findByText('Something went wrong')).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Go to the start' }).getAttribute('href')).toBe('/');
    expect(screen.getByRole('button', { name: 'Reload page' })).toBeTruthy();
    expect(reload).not.toHaveBeenCalled();
  });
});
