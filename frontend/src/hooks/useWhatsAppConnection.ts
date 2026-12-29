import { useEffect } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { whatsappApi, WhatsAppConnectionData } from '../api/whatsapp.api';
import { whatsappPollingInterval } from '../lib/queryPolicy';
import { useWorkspaceStore } from '../store/workspace.store';

export function useWhatsAppConnection() {
  const queryClient = useQueryClient();
  const { currentWorkspace } = useWorkspaceStore();
  const businessId = currentWorkspace?.id || 'default';

  const connectionQuery = useQuery({
    queryKey: ['whatsapp-connection', businessId],
    queryFn: whatsappApi.getConnection,
    refetchInterval: (query) => {
      return whatsappPollingInterval(query.state.data?.status, query.state.status);
    },
  });

  const status = connectionQuery.data?.status;

  // The sidebar dot, the mobile bar, Orders and the setup checklist read the workspace copy loaded at sign-in; keep its
  // WhatsApp flag in step with the live connection so they change the moment WhatsApp connects or drops.
  const liveConnected = status === undefined ? undefined : status === 'connected';
  useEffect(() => {
    if (liveConnected === undefined) return;
    const store = useWorkspaceStore.getState();
    if (store.currentWorkspace.id === businessId && Boolean(store.currentWorkspace.whatsappConnected) !== liveConnected) {
      store.setWorkspace({ whatsappConnected: liveConnected });
    }
  }, [liveConnected, businessId]);

  // Dedicated QR query - only triggered when connection is in qr_ready state
  const qrQuery = useQuery({
    queryKey: ['whatsapp-qr', businessId],
    queryFn: whatsappApi.getQr,
    enabled: status === 'qr_ready' || status === 'connecting',
    refetchInterval: status === 'qr_ready' || status === 'connecting' ? 3000 : false,
    staleTime: 2000,
  });

  const connectMutation = useMutation({
    mutationFn: whatsappApi.connect,
    onSuccess: (data: WhatsAppConnectionData) => {
      queryClient.setQueryData(['whatsapp-connection', businessId], data);
      queryClient.invalidateQueries({ queryKey: ['whatsapp-connection', businessId] });
      queryClient.invalidateQueries({ queryKey: ['whatsapp-qr', businessId] });
    },
  });

  const reconnectMutation = useMutation({
    mutationFn: whatsappApi.reconnect,
    onSuccess: (data: WhatsAppConnectionData) => {
      queryClient.setQueryData(['whatsapp-connection', businessId], data);
      queryClient.invalidateQueries({ queryKey: ['whatsapp-connection', businessId] });
      queryClient.invalidateQueries({ queryKey: ['whatsapp-qr', businessId] });
    },
  });

  const disconnectMutation = useMutation({
    mutationFn: whatsappApi.disconnect,
    onSuccess: () => {
      queryClient.setQueryData(['whatsapp-connection', businessId], {
        status: 'disconnected',
        transport: 'baileys',
        coex_enabled: false,
        coex_status: null,
        meta_waba_id: null,
        meta_phone_number_id: null,
        phone: null,
        display_phone_number: null,
        phone_number_id: null,
        qr_code: null,
        connected_at: null,
        last_seen_at: null,
        session_id: null,
        features: {
          baileys_gateway: false,
          meta_cloud_api: true,
        },
      });
      queryClient.removeQueries({ queryKey: ['whatsapp-qr', businessId] });
      queryClient.invalidateQueries({ queryKey: ['whatsapp-connection', businessId] });
    },
  });

  const connection = {
    ...(connectionQuery.data || {
      status: 'disconnected',
      phone: null,
    }),
    qrCode: qrQuery.data?.qrCode || connectionQuery.data?.qrCode || null,
  } as WhatsAppConnectionData;

  const errorMessage =
    (connectMutation.error as Error)?.message ||
    (connectionQuery.error as Error)?.message ||
    connection.lastError ||
    null;

  return {
    connection,
    // False only once the server says this restaurant has never connected a number (so the UI says "Connect", not "Reconnect").
    everConnected: connectionQuery.data ? Boolean(connectionQuery.data.connectedAt) : true,
    isLoading: connectionQuery.isLoading,
    connect: connectMutation.mutateAsync,
    isConnecting: connectMutation.isPending,
    reconnect: reconnectMutation.mutateAsync,
    isReconnecting: reconnectMutation.isPending,
    disconnect: disconnectMutation.mutateAsync,
    isDisconnecting: disconnectMutation.isPending,
    refetch: connectionQuery.refetch,
    errorMessage,
  };
}
