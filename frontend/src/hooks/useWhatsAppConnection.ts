import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { whatsappApi, WhatsAppConnectionData } from '../api/whatsapp.api';

export function useWhatsAppConnection() {
  const queryClient = useQueryClient();

  const connectionQuery = useQuery({
    queryKey: ['whatsapp-connection'],
    queryFn: whatsappApi.getConnection,
    refetchInterval: (query) => {
      const data = query.state.data;
      if (!data || data.status === 'connecting' || data.status === 'qr_ready' || data.status === 'reconnecting') {
        return 3000;
      }
      return 5000;
    },
  });

  const connectMutation = useMutation({
    mutationFn: whatsappApi.connect,
    onSuccess: (data: WhatsAppConnectionData) => {
      queryClient.setQueryData(['whatsapp-connection'], data);
      queryClient.invalidateQueries({ queryKey: ['whatsapp-connection'] });
    },
  });

  const reconnectMutation = useMutation({
    mutationFn: whatsappApi.reconnect,
    onSuccess: (data: WhatsAppConnectionData) => {
      queryClient.setQueryData(['whatsapp-connection'], data);
      queryClient.invalidateQueries({ queryKey: ['whatsapp-connection'] });
    },
  });

  const disconnectMutation = useMutation({
    mutationFn: whatsappApi.disconnect,
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['whatsapp-connection'] });
    },
  });

  const connection = connectionQuery.data || {
    status: 'disconnected',
    phone: null,
    qrCode: null,
  };

  const errorMessage =
    (connectMutation.error as Error)?.message ||
    (connectionQuery.error as Error)?.message ||
    connection.lastError ||
    null;

  return {
    connection,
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
