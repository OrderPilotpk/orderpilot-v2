import { useState, useEffect, useCallback, useRef } from 'react';
import { whatsappApi } from '../api/whatsapp.api';
import { useQueryClient } from '@tanstack/react-query';

declare global {
  interface Window {
    FB: any;
    fbAsyncInit: () => void;
  }
}

/**
 * When Meta's sign-in code arrives before its "finished" message, wait this long for the message (it carries the
 * WhatsApp account ids). It is NOT a limit on the owner: it starts only after the owner has finished every step in
 * Meta's window. If the message never comes, the server works the ids out from the code itself.
 */
const IDS_GRACE_MS = 1500;

/** The code is short-lived, so a dropped connection is retried straight away (a few times) with a short pause. */
const SUBMIT_ATTEMPTS = 3;
const SUBMIT_RETRY_PAUSE_MS = 1500;

const isNetworkFailure = (e: any) => !(typeof e?.status === 'number');

const wait = (ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms));

export function useMetaEmbeddedSignup() {
  const [isSdkLoaded, setIsSdkLoaded] = useState(false);
  const [isConnecting, setIsConnecting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // True when the number the owner just set up in Meta is connected to ANOTHER OrderPilot workspace and the server says it
  // may be moved here if the owner agrees (the server still checks with Meta that the owner controls that WhatsApp account).
  const [transferOffer, setTransferOffer] = useState(false);
  const queryClient = useQueryClient();
  // The sign-in that is in progress, if any, so it can be cancelled or replaced without leaving listeners behind.
  const activeAttempt = useRef<{ cancel: () => void } | null>(null);

  // The Meta app and sign-in configuration come from the server, never from values built into the dashboard.
  const [metaConfig, setMetaConfig] = useState<{ appId: string | null; configId: string | null } | null>(null);
  const appId = metaConfig?.appId ?? null;

  useEffect(() => {
    let active = true;
    whatsappApi
      .getMetaConfig()
      .then((config) => {
        if (active) setMetaConfig(config);
      })
      .catch(() => {
        if (active) setMetaConfig({ appId: null, configId: null });
      });
    return () => {
      active = false;
    };
  }, []);

  useEffect(() => {
    if (!appId) return;

    if (window.FB) {
      window.FB.init?.({ appId, cookie: true, xfbml: true, version: 'v21.0' });
      setIsSdkLoaded(true);
      return;
    }

    window.fbAsyncInit = function () {
      window.FB.init({
        appId: appId,
        cookie: true,
        xfbml: true,
        version: 'v21.0',
      });
      setIsSdkLoaded(true);
    };

    // Dynamically load Facebook SDK if not present
    if (!document.getElementById('facebook-jssdk')) {
      const js = document.createElement('script');
      js.id = 'facebook-jssdk';
      js.src = 'https://connect.facebook.net/en_US/sdk.js';
      js.async = true;
      js.defer = true;
      document.body.appendChild(js);
    }
  }, [appId]);

  // Leaving the page ends the attempt quietly.
  useEffect(() => () => activeAttempt.current?.cancel(), []);

  /** Stops waiting for the sign-in in progress (the owner can then start again). There is no automatic time limit. */
  const cancelSignup = useCallback(() => {
    activeAttempt.current?.cancel();
    setIsConnecting(false);
  }, []);

  const launchSignup = useCallback(async (
    manualDetails?: { waba_id: string; phone_number_id: string; access_token?: string },
    options?: { confirmTransfer?: boolean },
  ) => {
    // Starting again always replaces an earlier attempt, so nothing stale can answer for it.
    activeAttempt.current?.cancel();

    setIsConnecting(true);
    setError(null);
    setTransferOffer(false);
    const confirmTransfer = options?.confirmTransfer === true;

    // If manual details provided (for testing or direct setup)
    if (manualDetails?.waba_id && manualDetails?.phone_number_id) {
      try {
        await whatsappApi.metaConnect({
          waba_id: manualDetails.waba_id,
          phone_number_id: manualDetails.phone_number_id,
          accessToken: manualDetails.access_token,
        });
        await queryClient.invalidateQueries({ queryKey: ['whatsapp-connection'] });
        setIsConnecting(false);
        return;
      } catch (e: any) {
        setError(e.message || 'Failed to save Meta connection');
        setIsConnecting(false);
        return;
      }
    }

    if (!metaConfig?.appId || !metaConfig?.configId) {
      setError(
        metaConfig
          ? 'Meta sign-in is not set up for this environment yet. Please contact support.'
          : 'Meta sign-in is still loading. Please try again in a moment.',
      );
      setIsConnecting(false);
      return;
    }
    const configId = metaConfig.configId;

    if (!window.FB) {
      setError('Facebook SDK not loaded. Please refresh the page and try again.');
      setIsConnecting(false);
      return;
    }

    const isLocalhost = window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';
    if (window.location.protocol !== 'https:' && !isLocalhost) {
      setIsConnecting(false);
      setError('Meta SDK requires an HTTPS connection. Please access the app via HTTPS (e.g., Ngrok).');
      return;
    }

    let wabaId: string | null = null;
    let phoneNumberId: string | null = null;
    let finished = false; // this attempt is over (connected, failed, cancelled or replaced)
    let submitting = false;
    let graceTimer: ReturnType<typeof setTimeout> | null = null;

    const end = () => {
      finished = true;
      window.removeEventListener('message', messageListener);
      if (graceTimer) clearTimeout(graceTimer);
      if (activeAttempt.current === attempt) activeAttempt.current = null;
    };
    const attempt = { cancel: end };
    activeAttempt.current = attempt;

    const fail = (message: string) => {
      if (finished) return;
      end();
      setError(message);
      setIsConnecting(false);
    };

    // Sends Meta's code to our server. The code is single-use and short-lived, so this happens the moment it arrives.
    const submit = async (code: string) => {
      if (finished || submitting) return;
      submitting = true;
      for (let tryNumber = 1; tryNumber <= SUBMIT_ATTEMPTS; tryNumber++) {
        try {
          const newConnData = await whatsappApi.metaConnect({
            code,
            waba_id: wabaId || undefined,
            phone_number_id: phoneNumberId || undefined,
            confirm_transfer: confirmTransfer || undefined,
          });
          queryClient.setQueryData(['whatsapp-connection'], (old: any) => ({
            ...old,
            status: newConnData.status || 'connected',
            transport: 'meta_cloud',
            phone: newConnData.phone || old?.phone || null,
            metaWabaId: newConnData.metaWabaId || wabaId,
            metaPhoneNumberId: newConnData.metaPhoneNumberId || phoneNumberId || null,
          }));
          await queryClient.invalidateQueries({ queryKey: ['whatsapp-connection'] });
          await queryClient.refetchQueries({ queryKey: ['whatsapp-connection'] });
          end();
          setIsConnecting(false);
          return;
        } catch (e: any) {
          if (isNetworkFailure(e) && tryNumber < SUBMIT_ATTEMPTS) {
            await wait(SUBMIT_RETRY_PAUSE_MS);
            continue;
          }
          // The server may have connected before the answer was lost: refresh so the screen shows the truth.
          queryClient.invalidateQueries({ queryKey: ['whatsapp-connection'] });
          if (e?.code === 'META_ASSET_ALREADY_LINKED' && (e?.details as { can_transfer?: boolean } | undefined)?.can_transfer === true && !confirmTransfer) {
            setTransferOffer(true);
          }
          fail(
            isNetworkFailure(e)
              ? 'The connection to our server was lost while finishing the Meta setup. Check your internet and click Connect again.'
              : e?.message || 'Failed to complete Meta onboarding',
          );
          return;
        }
      }
    };

    // Meta's window reports the WhatsApp account ids in a message. Take them whenever they arrive; never act on
    // them alone (the sign-in code below is what finishes the connection).
    const messageListener = (event: MessageEvent) => {
      if (finished) return;
      const isFacebookOrigin =
        typeof event.origin === 'string' &&
        (event.origin.includes('facebook') || event.origin.includes('fbsbx'));

      if (!isFacebookOrigin) {
        return;
      }

      try {
        const payload = typeof event.data === 'string' ? JSON.parse(event.data) : event.data;
        if (payload?.type === 'WA_EMBEDDED_SIGNUP' || payload?.event === 'FINISH' || payload?.waba_id || payload?.data?.waba_id || payload?.session_info?.waba_id) {
          const extractedWaba =
            payload?.data?.waba_id ||
            payload?.waba_id ||
            payload?.event_data?.waba_id ||
            payload?.data?.sessionInfo?.waba_id ||
            payload?.sessionInfo?.waba_id ||
            payload?.data?.session_info?.waba_id ||
            payload?.session_info?.waba_id;

          const extractedPhoneId =
            payload?.data?.phone_number_id ||
            payload?.phone_number_id ||
            payload?.event_data?.phone_number_id ||
            payload?.data?.sessionInfo?.phone_number_id ||
            payload?.sessionInfo?.phone_number_id ||
            payload?.data?.session_info?.phone_number_id ||
            payload?.session_info?.phone_number_id;

          if (extractedWaba) wabaId = extractedWaba;
          if (extractedPhoneId) phoneNumberId = extractedPhoneId;

          if (payload?.event === 'CANCEL') {
            fail('The Meta setup was cancelled before it finished. Click Connect to start again.');
          }
        }
      } catch (err) {
        // Ignore non-JSON messages
      }
    };

    window.addEventListener('message', messageListener);

    // No timer runs while Meta's window is open: the owner can take as long as they need. This callback is called by
    // Meta when the owner finishes every step (with the code) or closes the window (without it).
    try {
      window.FB.login(
        (response: any) => {
          if (finished) return;
          const code = response?.authResponse?.code;
          if (!code) {
            fail('The Meta window was closed before the setup finished. Click Connect to start again.');
            return;
          }
          if (wabaId) {
            void submit(code);
          } else {
            // The ids normally arrive before the code. If not, allow a moment; the server can find them from the code.
            graceTimer = setTimeout(() => void submit(code), IDS_GRACE_MS);
          }
        },
        {
          config_id: configId,
          response_type: 'code',
          override_default_response_type: true,
          extras: {
            setup: {},
            version: 'v4',
            featureType: 'whatsapp_business_app_onboarding',
            sessionInfoVersion: '3',
            coex: true,
          },
        }
      );
    } catch (err: any) {
      fail(err?.message || 'Meta SDK login error.');
    }
  }, [metaConfig, queryClient]);

  const switchToBaileys = useCallback(async () => {
    setIsConnecting(true);
    try {
      await whatsappApi.switchToBaileys();
      await queryClient.invalidateQueries({ queryKey: ['whatsapp-connection'] });
    } catch (e: any) {
      setError(e.message || 'Failed to switch transport');
    } finally {
      setIsConnecting(false);
    }
  }, [queryClient]);

  /** The owner agreed to move the number here: Meta's window opens again (a fresh code proves control) and the server moves it. */
  const confirmTransfer = useCallback(() => {
    setTransferOffer(false);
    void launchSignup(undefined, { confirmTransfer: true });
  }, [launchSignup]);

  const dismissTransfer = useCallback(() => setTransferOffer(false), []);

  return {
    isSdkLoaded,
    isConnecting,
    error,
    launchSignup,
    cancelSignup,
    switchToBaileys,
    transferOffer,
    confirmTransfer,
    dismissTransfer,
  };
}
