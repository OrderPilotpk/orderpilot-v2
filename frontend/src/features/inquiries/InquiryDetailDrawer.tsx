import { useState, useEffect } from 'react';
import { useUIStore } from '../../store/ui.store';
import { useInquiries } from '../../hooks/useInquiries';
import {
  Sheet,
  SheetContent,
} from '../../components/ui/sheet';
import { Button } from '../../components/ui/button';
import {
  Phone,
  Mail,
  User,
  Briefcase,
  CheckCircle2,
  XCircle,
  RotateCcw,
  Save,
} from 'lucide-react';
import { InquiryStatus } from '../../types';

export function InquiryDetailDrawer() {
  const { inquiryDetailOpen, selectedInquiryId, closeInquiryDetail } = useUIStore();
  const { inquiries, updateInquiryStatus, updateInquiryNotes } = useInquiries();

  const inquiry = inquiries.find((i) => i.id === selectedInquiryId);

  const [noteText, setNoteText] = useState('');
  const [isSavingNote, setIsSavingNote] = useState(false);
  const [noteSavedFeedback, setNoteSavedFeedback] = useState(false);

  useEffect(() => {
    if (inquiry) {
      setNoteText(inquiry.notes || '');
      setNoteSavedFeedback(false);
    }
  }, [inquiry]);

  if (!inquiry) return null;

  const handleStatusChange = async (nextStatus: InquiryStatus) => {
    await updateInquiryStatus(inquiry.id, nextStatus);
  };

  const handleSaveNotes = async () => {
    setIsSavingNote(true);
    await updateInquiryNotes(inquiry.id, noteText);
    setIsSavingNote(false);
    setNoteSavedFeedback(true);
    setTimeout(() => setNoteSavedFeedback(false), 2500);
  };

  const statusStyles: Record<InquiryStatus, { bg: string; text: string; border: string; label: string }> = {
    new: { bg: 'bg-blue-50', text: 'text-blue-700', border: 'border-blue-200/80', label: 'New Inquiry' },
    contacted: { bg: 'bg-amber-50', text: 'text-amber-700', border: 'border-amber-200/80', label: 'Contacted' },
    qualified: { bg: 'bg-emerald-50', text: 'text-[#16A34A]', border: 'border-emerald-200/80', label: 'Qualified' },
    closed: { bg: 'bg-purple-50', text: 'text-purple-700', border: 'border-purple-200/80', label: 'Closed / Won' },
    lost: { bg: 'bg-rose-50', text: 'text-rose-700', border: 'border-rose-200/80', label: 'Lost' },
  };

  const currentStatus = statusStyles[inquiry.status] || statusStyles.new;

  return (
    <Sheet open={inquiryDetailOpen} onOpenChange={(open) => !open && closeInquiryDetail()}>
      <SheetContent side="right" className="overflow-y-auto w-full sm:max-w-lg p-0">
        {/* Header */}
        <div className="p-6 border-b border-slate-100 bg-slate-50/50">
          <div className="flex items-center justify-between mb-2">
            <div className="flex items-center gap-2">
              <span className="font-mono text-sm font-bold text-[#16A34A]">
                {inquiry.inquiryNumber}
              </span>
              <span className="text-xs text-slate-400">•</span>
              <span className="text-xs text-slate-500 capitalize">
                Via {inquiry.source}
              </span>
            </div>

            <span className={`text-xs font-semibold px-2.5 py-0.5 rounded-full border capitalize ${currentStatus.bg} ${currentStatus.text} ${currentStatus.border}`}>
              {currentStatus.label}
            </span>
          </div>

          <h2 className="text-xl font-bold text-slate-900">
            {inquiry.serviceName}
          </h2>
          <p className="text-xs text-slate-500 mt-1">
            Client requirement intake & operational follow-up
          </p>
        </div>

        {/* Action Bar (Lifecycle Buttons) */}
        <div className="p-4 bg-slate-50/80 border-b border-slate-100 flex flex-wrap items-center gap-2">
          {inquiry.status === 'new' && (
            <Button
              size="sm"
              onClick={() => handleStatusChange('contacted')}
              className="bg-amber-600 hover:bg-amber-700 text-white text-xs font-semibold gap-1.5 rounded-xl h-9 px-3.5"
            >
              <Phone className="w-3.5 h-3.5" />
              <span>Mark Contacted</span>
            </Button>
          )}

          {inquiry.status === 'contacted' && (
            <Button
              size="sm"
              onClick={() => handleStatusChange('qualified')}
              className="bg-[#16A34A] hover:bg-[#15803D] text-white text-xs font-semibold gap-1.5 rounded-xl h-9 px-3.5"
            >
              <CheckCircle2 className="w-3.5 h-3.5" />
              <span>Mark Qualified</span>
            </Button>
          )}

          {inquiry.status === 'qualified' && (
            <Button
              size="sm"
              onClick={() => handleStatusChange('closed')}
              className="bg-[#16A34A] hover:bg-[#15803D] text-white text-xs font-semibold gap-1.5 rounded-xl h-9 px-3.5"
            >
              <CheckCircle2 className="w-3.5 h-3.5" />
              <span>Close Inquiry (Won)</span>
            </Button>
          )}

          {inquiry.status !== 'closed' && inquiry.status !== 'lost' && (
            <Button
              size="sm"
              variant="outline"
              onClick={() => handleStatusChange('lost')}
              className="text-xs border-rose-200 text-rose-700 hover:bg-rose-50 font-medium gap-1.5 rounded-xl h-9 px-3.5"
            >
              <XCircle className="w-3.5 h-3.5" />
              <span>Mark Lost</span>
            </Button>
          )}

          {(inquiry.status === 'closed' || inquiry.status === 'lost') && (
            <Button
              size="sm"
              variant="outline"
              onClick={() => handleStatusChange('new')}
              className="text-xs border-slate-200 text-slate-700 hover:bg-slate-50 font-medium gap-1.5 rounded-xl h-9 px-3.5"
            >
              <RotateCcw className="w-3.5 h-3.5" />
              <span>Reopen Inquiry</span>
            </Button>
          )}
        </div>

        {/* Content Body */}
        <div className="p-6 space-y-6">
          {/* Customer & Contact Info */}
          <div className="space-y-2.5">
            <h3 className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
              Client Information
            </h3>
            <div className="p-5 rounded-2xl border border-slate-200/80 bg-white space-y-3 shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
              <div className="flex items-center justify-between">
                <div className="flex items-center gap-2.5">
                  <User className="w-4 h-4 text-[#16A34A]" />
                  <span className="text-sm font-bold text-slate-900">
                    {inquiry.customerName}
                  </span>
                </div>
              </div>

              <div className="pt-3 border-t border-slate-100 grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs">
                <div className="flex items-center gap-2 text-slate-500">
                  <Phone className="w-3.5 h-3.5 text-[#16A34A]" />
                  <span className="font-medium text-slate-800">{inquiry.customerPhone}</span>
                </div>
                {inquiry.customerEmail && (
                  <div className="flex items-center gap-2 text-slate-500">
                    <Mail className="w-3.5 h-3.5 text-[#16A34A]" />
                    <span className="font-medium text-slate-800 truncate">{inquiry.customerEmail}</span>
                  </div>
                )}
              </div>
            </div>
          </div>

          {/* Requirement Summary */}
          <div className="space-y-2.5">
            <h3 className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
              Requirement / Message Summary
            </h3>
            <div className="p-5 rounded-2xl border border-slate-200/80 bg-slate-50/50 space-y-2.5">
              <div className="flex items-center gap-2 text-xs font-bold text-slate-900">
                <Briefcase className="w-4 h-4 text-[#16A34A]" />
                <span>Requested Service: {inquiry.serviceName}</span>
              </div>
              <p className="text-xs text-slate-600 leading-relaxed bg-white p-3.5 rounded-xl border border-slate-200/80 shadow-xs">
                "{inquiry.messageSummary}"
              </p>
            </div>
          </div>

          {/* Timestamps */}
          <div className="grid grid-cols-2 gap-3.5">
            <div className="p-4 rounded-2xl border border-slate-200/80 bg-white">
              <span className="text-[10px] font-bold text-slate-400 uppercase tracking-wider">Created</span>
              <p className="text-xs font-bold text-slate-900 mt-1">{inquiry.createdAt}</p>
            </div>
            <div className="p-4 rounded-2xl border border-slate-200/80 bg-white">
              <span className="text-[10px] font-bold text-slate-400 uppercase tracking-wider">Last Contact</span>
              <p className="text-xs font-bold text-slate-900 mt-1">{inquiry.lastContactDate}</p>
            </div>
          </div>

          {/* Internal Operational Notes */}
          <div className="space-y-2.5">
            <div className="flex items-center justify-between">
              <h3 className="text-[11px] font-bold uppercase tracking-wider text-slate-500">
                Internal Operational Note
              </h3>
              {noteSavedFeedback && (
                <span className="text-[11px] text-[#16A34A] font-semibold flex items-center gap-1">
                  <CheckCircle2 className="w-3.5 h-3.5" /> Saved
                </span>
              )}
            </div>
            <div className="space-y-2.5">
              <textarea
                rows={3}
                value={noteText}
                onChange={(e) => setNoteText(e.target.value)}
                placeholder="Add operational notes about service scope, visit timings, or client follow-ups..."
                className="w-full text-xs p-3.5 rounded-xl border border-slate-200 bg-white focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] outline-none resize-none"
              />
              <div className="flex justify-end">
                <Button
                  size="sm"
                  variant="outline"
                  onClick={handleSaveNotes}
                  disabled={isSavingNote}
                  className="text-xs font-semibold text-slate-700 border-slate-200 hover:bg-slate-50 gap-1.5 rounded-xl h-9 px-3.5"
                >
                  <Save className="w-3.5 h-3.5 text-[#16A34A]" />
                  <span>{isSavingNote ? 'Saving...' : 'Save Note'}</span>
                </Button>
              </div>
            </div>
          </div>
        </div>
      </SheetContent>
    </Sheet>
  );
}
