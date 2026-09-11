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

  const statusStyles: Record<InquiryStatus, { bg: string; text: string; label: string }> = {
    new: { bg: 'bg-blue-100', text: 'text-blue-800', label: 'New Inquiry' },
    contacted: { bg: 'bg-amber-100', text: 'text-amber-800', label: 'Contacted' },
    qualified: { bg: 'bg-emerald-100', text: 'text-emerald-800', label: 'Qualified' },
    closed: { bg: 'bg-purple-100', text: 'text-purple-800', label: 'Closed / Won' },
    lost: { bg: 'bg-rose-100', text: 'text-rose-800', label: 'Lost' },
  };

  const currentStatus = statusStyles[inquiry.status] || statusStyles.new;

  return (
    <Sheet open={inquiryDetailOpen} onOpenChange={(open) => !open && closeInquiryDetail()}>
      <SheetContent side="right" className="overflow-y-auto w-full sm:max-w-lg p-0">
        {/* Header */}
        <div className="p-6 border-b border-brand-border bg-brand-bg/40">
          <div className="flex items-center justify-between mb-2">
            <div className="flex items-center gap-2">
              <span className="font-mono text-sm font-bold text-brand-navy">
                {inquiry.inquiryNumber}
              </span>
              <span className="text-xs text-brand-muted">•</span>
              <span className="text-xs text-brand-muted capitalize">
                Via {inquiry.source}
              </span>
            </div>

            <span className={`text-xs font-bold px-3 py-1 rounded-full ${currentStatus.bg} ${currentStatus.text}`}>
              {currentStatus.label}
            </span>
          </div>

          <h2 className="text-xl font-bold text-brand-navy">
            {inquiry.serviceName}
          </h2>
          <p className="text-xs text-brand-muted mt-1">
            Client requirement intake & operational follow-up
          </p>
        </div>

        {/* Action Bar (Lifecycle Buttons) */}
        <div className="p-4 bg-brand-bg/60 border-b border-brand-border flex flex-wrap items-center gap-2">
          {inquiry.status === 'new' && (
            <Button
              size="sm"
              onClick={() => handleStatusChange('contacted')}
              className="bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold gap-1.5"
            >
              <Phone className="w-3.5 h-3.5" />
              <span>Mark Contacted</span>
            </Button>
          )}

          {inquiry.status === 'contacted' && (
            <Button
              size="sm"
              onClick={() => handleStatusChange('qualified')}
              className="bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold gap-1.5"
            >
              <CheckCircle2 className="w-3.5 h-3.5" />
              <span>Mark Qualified</span>
            </Button>
          )}

          {inquiry.status === 'qualified' && (
            <Button
              size="sm"
              onClick={() => handleStatusChange('closed')}
              className="bg-brand-primary hover:bg-brand-primary-hover text-white text-xs font-bold gap-1.5"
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
              className="text-xs border-rose-200 text-rose-700 hover:bg-rose-50 font-medium gap-1.5"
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
              className="text-xs border-brand-border text-brand-navy hover:bg-brand-bg font-medium gap-1.5"
            >
              <RotateCcw className="w-3.5 h-3.5" />
              <span>Reopen Inquiry</span>
            </Button>
          )}
        </div>

        {/* Content Body */}
        <div className="p-6 space-y-6">
          {/* Customer & Contact Info */}
          <div className="space-y-3">
            <h3 className="text-xs font-bold uppercase tracking-wider text-brand-muted">
              Client Information
            </h3>
            <div className="p-4 rounded-xl border border-brand-border bg-white space-y-2.5">
              <div className="flex items-center justify-between">
                <div className="flex items-center gap-2">
                  <User className="w-4 h-4 text-brand-primary" />
                  <span className="text-sm font-bold text-brand-navy">
                    {inquiry.customerName}
                  </span>
                </div>
              </div>

              <div className="pt-2 border-t border-brand-border/60 grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs">
                <div className="flex items-center gap-1.5 text-brand-muted">
                  <Phone className="w-3.5 h-3.5 text-brand-primary" />
                  <span className="font-medium text-brand-navy">{inquiry.customerPhone}</span>
                </div>
                {inquiry.customerEmail && (
                  <div className="flex items-center gap-1.5 text-brand-muted">
                    <Mail className="w-3.5 h-3.5 text-brand-primary" />
                    <span className="font-medium text-brand-navy truncate">{inquiry.customerEmail}</span>
                  </div>
                )}
              </div>
            </div>
          </div>

          {/* Requirement Summary */}
          <div className="space-y-3">
            <h3 className="text-xs font-bold uppercase tracking-wider text-brand-muted">
              Requirement / Message Summary
            </h3>
            <div className="p-4 rounded-xl border border-brand-border bg-brand-bg/30 space-y-2">
              <div className="flex items-center gap-2 text-xs font-bold text-brand-navy">
                <Briefcase className="w-4 h-4 text-brand-primary" />
                <span>Requested Service: {inquiry.serviceName}</span>
              </div>
              <p className="text-xs text-brand-slate leading-relaxed bg-white p-3 rounded-lg border border-brand-border/60">
                "{inquiry.messageSummary}"
              </p>
            </div>
          </div>

          {/* Timestamps */}
          <div className="grid grid-cols-2 gap-3">
            <div className="p-3.5 rounded-xl border border-brand-border bg-white">
              <span className="text-[10px] font-bold text-brand-muted uppercase">Created</span>
              <p className="text-xs font-bold text-brand-navy mt-0.5">{inquiry.createdAt}</p>
            </div>
            <div className="p-3.5 rounded-xl border border-brand-border bg-white">
              <span className="text-[10px] font-bold text-brand-muted uppercase">Last Contact</span>
              <p className="text-xs font-bold text-brand-navy mt-0.5">{inquiry.lastContactDate}</p>
            </div>
          </div>

          {/* Internal Operational Notes */}
          <div className="space-y-3">
            <div className="flex items-center justify-between">
              <h3 className="text-xs font-bold uppercase tracking-wider text-brand-muted">
                Internal Operational Note
              </h3>
              {noteSavedFeedback && (
                <span className="text-[11px] text-emerald-600 font-semibold flex items-center gap-1">
                  <CheckCircle2 className="w-3 h-3" /> Saved
                </span>
              )}
            </div>
            <div className="space-y-2">
              <textarea
                rows={3}
                value={noteText}
                onChange={(e) => setNoteText(e.target.value)}
                placeholder="Add operational notes about service scope, visit timings, or client follow-ups..."
                className="w-full text-xs p-3 rounded-xl border border-brand-border focus:ring-1 focus:ring-brand-primary focus:outline-none resize-none"
              />
              <div className="flex justify-end">
                <Button
                  size="sm"
                  variant="outline"
                  onClick={handleSaveNotes}
                  disabled={isSavingNote}
                  className="text-xs font-semibold text-brand-navy border-brand-border gap-1"
                >
                  <Save className="w-3.5 h-3.5 text-brand-primary" />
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
