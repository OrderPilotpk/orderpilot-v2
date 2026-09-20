import { useState, useEffect, useCallback } from 'react';
import { whatsappApi } from '../api/whatsapp.api';
import { useQueryClient } from '@tanstack/react-query';

declare global {
  interface Window {
    FB: any;
    fbAsyncInit: () => void;
  }
}

export function useMetaEmbeddedSignup() {
  const [isSdkLoaded, setIsSdkLoaded] = useState(false);
  const [isConnecting, setIsConnecting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const queryClient = useQueryClient();

  const appId = import.meta.env.VITE_META_APP_ID || '1290604882561765';
  const configId = import.meta.env.VITE_META_CONFIG_ID || '1513176547271129';

  useEffect(() => {
    if (window.FB) {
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

  const launchSignup = useCallback(async (manualDetails?: { waba_id: string; phone_number_id: string; access_token?: string }) => {
    setIsConnecting(true);
    setError(null);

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

    if (!window.FB) {
      setError('Facebook SDK not loaded. Please refresh the page and try again.');
      setIsConnecting(false);
      return;
    }

    let authCode: string | null = null;
    let wabaId: string | null = null;
    let phoneNumberId: string | null = null;
    let isSubmitting = false;
    let submitTimer: ReturnType<typeof setTimeout> | null = null;
    let safetyTimer: ReturnType<typeof setTimeout> | null = null;

    const cleanup = () => {
      window.removeEventListener('message', messageListener);
      if (submitTimer) clearTimeout(submitTimer);
      if (safetyTimer) clearTimeout(safetyTimer);
    };

    const executeSubmission = async () => {
      if (isSubmitting) return;
      if (wabaId) {
        isSubmitting = true;
        try {
          const newConnData = await whatsappApi.metaConnect({
            code: authCode || undefined,
            waba_id: wabaId,
            phone_number_id: phoneNumberId || undefined,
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
        } catch (e: any) {
          setError(e.message || 'Failed to complete Meta onboarding');
        } finally {
          setIsConnecting(false);
          cleanup();
        }
      }
    };

    const scheduleSubmission = () => {
      if (isSubmitting) return;

      if (submitTimer) clearTimeout(submitTimer);
      submitTimer = setTimeout(() => {
        if (wabaId) {
          executeSubmission();
        }
      }, 1000);
    };

    const messageListener = async (event: MessageEvent) => {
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

          if (payload?.event === 'FINISH' || wabaId) {
            scheduleSubmission();
          } else if (payload?.event === 'CANCEL') {
            setIsConnecting(false);
            cleanup();
          }
        }
      } catch (err) {
        // Ignore non-JSON messages
      }
    };

    window.addEventListener('message', messageListener);

    // 60-second safety timer to clear loading spinner if window is closed or abandoned
    safetyTimer = setTimeout(() => {
      if (!isSubmitting && !wabaId && !phoneNumberId) {
        setIsConnecting(false);
        cleanup();
      }
    }, 60000);

    try {
      const isLocalhost = window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';
      if (window.location.protocol !== 'https:' && !isLocalhost) {
        setIsConnecting(false);
        cleanup();
        setError('Meta SDK requires an HTTPS connection. Please access the app via HTTPS (e.g., Ngrok).');
        return;
      }

      window.FB.login(
        (response: any) => {
          if (response.authResponse?.code) {
            authCode = response.authResponse.code;
          }
          if (wabaId && phoneNumberId) {
            scheduleSubmission();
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
      setIsConnecting(false);
      cleanup();
      setError(err?.message || 'Meta SDK login error.');
    }
  }, [configId, queryClient]);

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

  const revokeMetaSession = useCallback(() => {
    if (window.FB && typeof window.FB.api === 'function') {
      try {
        window.FB.api('/me/permissions', 'delete', (response: any) => {
          console.log('[Meta SDK] Revoked browser permissions on disconnect:', response);
        });
      } catch (e) {
        console.warn('[Meta SDK] Revoke client session error:', e);
      }
    }
  }, []);

  return {
    isSdkLoaded,
    isConnecting,
    error,
    launchSignup,
    switchToBaileys,
    revokeMetaSession,
  };
}
