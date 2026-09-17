import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { broadcastsApi } from '../../api/broadcasts.api';
import { Button } from '../../components/ui/button';
import { Card } from '../../components/ui/card';
import { StatusBadge } from '../../components/shared/StatusBadge';
import {
  Megaphone,
  Send,
  Users,
  Smartphone,
  CheckCircle2,
  Clock,
  Sparkles,
  CheckCheck,
} from 'lucide-react';
import { cn } from '../../lib/utils';
import { useWorkspaceStore } from '../../store/workspace.store';

export function BroadcastPage() {
  const currentWorkspace = useWorkspaceStore((s) => s.currentWorkspace);
  const { data: campaigns = [], refetch } = useQuery({
    queryKey: ['broadcast-campaigns'],
    queryFn: broadcastsApi.getCampaigns,
  });

  const [campaignName, setCampaignName] = useState('Weekend Special Deal');
  const [audience, setAudience] = useState<'all' | 'active_30d' | 'inactive_60d' | 'vip'>('all');
  const [message, setMessage] = useState(
    'Salam {{customer_name}}! {{business_name}} is offering an exclusive deal this weekend. Reply "YES" to claim your voucher!'
  );
  const [isSending, setIsSending] = useState(false);
  const [sentSuccess, setSentSuccess] = useState(false);

  const audienceCounts = {
    all: 342,
    active_30d: 180,
    inactive_60d: 95,
    vip: 48,
  };

  const recipientCount = audienceCounts[audience];

  const handleInsertTag = (tag: string) => {
    setMessage((prev) => `${prev} {{${tag}}}`);
  };

  const handleSend = async () => {
    setIsSending(true);
    await broadcastsApi.createCampaign({
      name: campaignName,
      messageText: message,
      targetAudience: audience,
      recipientCount,
      status: 'completed',
    });
    setIsSending(false);
    setSentSuccess(true);
    refetch();
    setTimeout(() => setSentSuccess(false), 4000);
  };

  const previewMessage = message
    .replace(/\{\{customer_name\}\}/g, 'Bilawal Memon')
    .replace(/\{\{business_name\}\}/g, currentWorkspace.name);

  return (
    <div className="space-y-6">
      {/* Header */}
      <div>
        <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-slate-900">
          WhatsApp Broadcast Campaigns
        </h1>
        <p className="text-sm text-slate-500 mt-1">
          Send high-conversion promotional WhatsApp messages directly to your past customer database.
        </p>
      </div>

      {sentSuccess && (
        <div className="p-4 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 flex items-center gap-3">
          <CheckCircle2 className="w-5 h-5 shrink-0 text-[#16A34A]" />
          <div>
            <h4 className="font-bold text-sm">Campaign Dispatched Successfully!</h4>
            <p className="text-xs text-emerald-700">
              Sent to {recipientCount} customer WhatsApp numbers in Hyderabad.
            </p>
          </div>
        </div>
      )}

      {/* Composer & Phone Mockup Split */}
      <div className="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
        {/* Left: Message Composer */}
        <Card className="lg:col-span-7 p-6 sm:p-8 space-y-6 rounded-2xl border border-slate-200/80 shadow-[0_1px_3px_rgba(0,0,0,0.02)] bg-white">
          <div className="space-y-1.5">
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
              Campaign Name (Internal)
            </label>
            <input
              type="text"
              value={campaignName}
              onChange={(e) => setCampaignName(e.target.value)}
              className="w-full h-11 px-3.5 rounded-xl border border-slate-200 text-sm text-slate-900 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none shadow-xs"
              placeholder="e.g. Weekend Flash Sale"
            />
          </div>

          {/* Target Audience Selector */}
          <div className="space-y-2">
            <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
              Target Audience
            </label>
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-2">
              {[
                { id: 'all', label: 'All Contacts', count: 342 },
                { id: 'active_30d', label: 'Active 30 Days', count: 180 },
                { id: 'inactive_60d', label: 'Lapsed (60d)', count: 95 },
                { id: 'vip', label: '⭐ VIP Buyers', count: 48 },
              ].map((aud) => (
                <button
                  key={aud.id}
                  type="button"
                  onClick={() => setAudience(aud.id as any)}
                  className={cn(
                    'p-3 rounded-xl border text-left transition-all',
                    audience === aud.id
                      ? 'border-[#16A34A] bg-emerald-50/50 text-slate-900 ring-1 ring-[#16A34A]'
                      : 'border-slate-200 bg-white text-slate-500 hover:bg-slate-50'
                  )}
                >
                  <span className="block text-xs font-semibold">{aud.label}</span>
                  <span className="block text-sm font-bold text-slate-900 mt-1">
                    {aud.count} recipients
                  </span>
                </button>
              ))}
            </div>
          </div>

          {/* Message Text Editor */}
          <div className="space-y-2">
            <div className="flex items-center justify-between">
              <label className="text-[11px] font-bold uppercase tracking-wider text-slate-500 block mb-1.5">
                WhatsApp Message Body
              </label>
              <div className="flex items-center gap-1.5 text-xs">
                <span className="text-slate-400">Variables:</span>
                <button
                  type="button"
                  onClick={() => handleInsertTag('customer_name')}
                  className="px-2 py-0.5 rounded-lg bg-slate-100 border border-slate-200 hover:bg-slate-200 text-[11px] font-semibold text-slate-700"
                >
                  + customer_name
                </button>
              </div>
            </div>
            <textarea
              rows={5}
              value={message}
              onChange={(e) => setMessage(e.target.value)}
              className="w-full text-sm p-3.5 rounded-xl border border-slate-200 text-slate-900 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none shadow-xs"
            />
          </div>

          <div className="flex items-center justify-between pt-4 border-t border-slate-100">
            <span className="text-xs text-slate-500">
              Estimated Delivery: <strong className="text-slate-900">{recipientCount} WhatsApp Numbers</strong>
            </span>
            <Button
              onClick={handleSend}
              disabled={isSending || !message.trim()}
              className="font-semibold gap-2 bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl shadow-xs"
            >
              <Send className="w-4 h-4" />
              <span>{isSending ? 'Dispatching...' : `Broadcast to ${recipientCount}`}</span>
            </Button>
          </div>
        </Card>

        {/* Right: Realistic Phone Mockup */}
        <div className="lg:col-span-5 flex flex-col items-center">
          <div className="w-[300px] sm:w-[320px] rounded-[36px] border-4 border-slate-800 bg-[#E5DDD5] p-3 shadow-xl relative overflow-hidden">
            {/* Phone Notch */}
            <div className="w-24 h-4 bg-slate-800 rounded-full mx-auto mb-2" />

            {/* WhatsApp Mockup Header */}
            <div className="bg-[#075E54] text-white p-2.5 rounded-t-xl flex items-center gap-2 text-xs">
              <div className="w-7 h-7 rounded-full bg-white flex items-center justify-center text-slate-900 font-bold text-[10px]">
                {currentWorkspace.name.substring(0, 2).toUpperCase()}
              </div>
              <div className="min-w-0">
                <span className="font-bold block truncate">{currentWorkspace.name}</span>
                <span className="text-[9px] text-emerald-200 block">Verified Business Account</span>
              </div>
            </div>

            {/* Chat Canvas with Wallpaper */}
            <div className="p-3 min-h-[300px] flex flex-col justify-end">
              <div className="bg-[#DCFCE7] text-slate-900 rounded-2xl rounded-tr-none p-3 shadow-xs text-xs leading-relaxed">
                <p className="whitespace-pre-line">{previewMessage}</p>
                <div className="flex items-center justify-end gap-1 mt-1 text-[9px] text-slate-500">
                  <span>Just now</span>
                  <CheckCheck className="w-3 h-3 text-[#34B7F1]" />
                </div>
              </div>
            </div>

            {/* Home indicator bar */}
            <div className="w-28 h-1 bg-slate-400 rounded-full mx-auto mt-3" />
          </div>

          <p className="text-[11px] text-slate-400 mt-3 text-center">
            Live recipient preview using sample customer name "Bilawal Memon"
          </p>
        </div>
      </div>

      {/* Broadcast History Table */}
      <div className="space-y-3">
        <h3 className="font-bold text-base text-slate-900">
          Past Broadcast Campaigns
        </h3>
        <div className="border border-slate-200/80 rounded-2xl bg-white shadow-[0_1px_3px_rgba(0,0,0,0.02)] overflow-hidden">
          <table className="w-full text-xs text-left">
            <thead className="bg-slate-50/70 text-slate-400 uppercase tracking-wider font-bold text-[11px] border-b border-slate-200/80">
              <tr>
                <th className="p-3.5">Campaign Name</th>
                <th className="p-3.5">Dispatched</th>
                <th className="p-3.5">Audience Segment</th>
                <th className="p-3.5">Recipients</th>
                <th className="p-3.5">Delivered</th>
                <th className="p-3.5">Status</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {campaigns.map((camp) => (
                <tr key={camp.id} className="hover:bg-slate-50/60 transition-colors">
                  <td className="p-3.5 font-bold text-slate-900">
                    {camp.name}
                  </td>
                  <td className="p-3.5 text-slate-400">{camp.sentAt}</td>
                  <td className="p-3.5 capitalize font-medium text-slate-700">
                    {camp.targetAudience.replace('_', ' ')}
                  </td>
                  <td className="p-3.5 font-bold text-slate-900">
                    {camp.recipientCount}
                  </td>
                  <td className="p-3.5 font-semibold text-emerald-700">
                    {camp.deliveryRate}% ({camp.deliveredCount})
                  </td>
                  <td className="p-3.5">
                    <StatusBadge status={camp.status} />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}
