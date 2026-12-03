import { useEffect } from 'react';
import { useRouteError } from 'react-router-dom';
import { isStaleChunkError, pageControls, reloadForNewVersion } from '../lib/staleVersion';

/**
 * What the owner sees when a page fails to load or crashes, instead of the router's raw "Unexpected Application
 * Error!". The usual cause after a deploy is an old tab asking for files that were replaced: that reloads itself once.
 */
export function AppErrorPage() {
  const error = useRouteError();
  const isNewVersion = isStaleChunkError(error);

  useEffect(() => {
    if (isNewVersion) reloadForNewVersion();
  }, [isNewVersion]);

  return (
    <div className="flex min-h-screen items-center justify-center bg-slate-50 p-6" data-testid="app-error-page">
      <div className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-7 text-center shadow-sm">
        <h1 className="text-lg font-bold text-slate-900">{isNewVersion ? 'A new version of OrderPilot is ready' : 'Something went wrong'}</h1>
        <p className="mt-2 text-sm text-slate-600">
          {isNewVersion
            ? 'This page was opened before an update. Reloading takes a moment and your orders and chats are not affected.'
            : 'The page could not be shown. Reloading usually fixes it. If it keeps happening, tell us what you were doing.'}
        </p>
        <div className="mt-5 flex flex-wrap justify-center gap-2.5">
          <button
            type="button"
            onClick={() => pageControls.reload()}
            className="rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800"
          >
            Reload page
          </button>
          {!isNewVersion && (
            <a href="/" className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
              Go to the start
            </a>
          )}
        </div>
      </div>
    </div>
  );
}
