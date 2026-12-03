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
    contacted: { bg: 'bg-warning-soft', text: 'text-warning', border: 'border-warning/30', label: 'Contacted' },
    qualified: { bg: 'bg-accent-soft', text: 'text-accent', border: 'border-accent/30', label: 'Qualified' },
    closed: { bg: 'bg-purple-50', text: 'text-purple-700', border: 'border-purple-200/80', label: 'Closed / Won' },
    lost: { bg: 'bg-danger-soft', text: 'text-danger', border: 'border-danger/30', label: 'Lost' },
  };

  const currentStatus = statusStyles[inquiry.status] || statusStyles.new;

  return (
    <Sheet open={inquiryDetailOpen} onOpenChange={(open) => !open && closeInquiryDetail()}>
      <SheetContent side="right" className="overflow-y-auto w-full sm:max-w-lg p-0">
        {/* Header */}
        <div className="p-6 border-b border-line bg-counter">
          <div className="flex items-center justify-between mb-2">
            <div className="flex items-center gap-2">
              <span className="font-mono text-sm font-bold text-accent">
                {inquiry.inquiryNumber}
              </span>
              <span className="text-xs text-ink-subtle">•</span>
              <span className="text-xs text-ink-muted capitalize">
                Via {inquiry.source}
              </span>
            </div>

            <span className={`text-xs font-semibold px-2.5 py-0.5 rounded-full border capitalize ${currentStatus.bg} ${currentStatus.text} ${currentStatus.border}`}>
              {currentStatus.label}
            </span>
          </div>

          <h2 className="text-xl font-bold text-ink">
            {inquiry.serviceName}
          </h2>
          <p className="text-xs text-ink-muted mt-1">
            Client requirement intake & operational follow-up
          </p>
        </div>

        {/* Action Bar (Lifecycle Buttons) */}
        <div className="p-4 bg-counter border-b border-line flex flex-wrap items-center gap-2">
          {inquiry.status === 'new' && (
            <Button
              size="sm"
              onClick={() => handleStatusChange('contacted')}
              className="bg-amber-600 hover:bg-amber-700 text-white text-xs font-semibold gap-1.5 rounded-lg h-9 px-3.5"
            >
              <Phone className="w-3.5 h-3.5" />
              <span>Mark Contacted</span>
            </Button>
          )}

          {inquiry.status === 'contacted' && (
            <Button
              size="sm"
              onClick={() => handleStatusChange('qualified')}
              className="bg-accent hover:bg-accent-strong text-white text-xs font-semibold gap-1.5 rounded-lg h-9 px-3.5"
            >
              <CheckCircle2 className="w-3.5 h-3.5" />
              <span>Mark Qualified</span>
            </Button>
          )}

          {inquiry.status === 'qualified' && (
            <Button
              size="sm"
              onClick={() => handleStatusChange('closed')}
              className="bg-accent hover:bg-accent-strong text-white text-xs font-semibold gap-1.5 rounded-lg h-9 px-3.5"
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
              className="text-xs border-danger/30 text-danger hover:bg-danger-soft font-medium gap-1.5 rounded-lg h-9 px-3.5"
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
              className="text-xs border-line text-ink hover:bg-counter font-medium gap-1.5 rounded-lg h-9 px-3.5"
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
            <h3 className="text-[11px] font-bold uppercase tracking-wider text-ink-muted">
              Client Information
            </h3>
            <div className="p-5 rounded-2xl border border-line bg-paper space-y-3 shadow-[0_1px_3px_rgba(0,0,0,0.02)]">
              <div className="flex items-center justify-between">
                <div className="flex items-center gap-2.5">
                  <User className="w-4 h-4 text-accent" />
                  <span className="text-sm font-bold text-ink">
                    {inquiry.customerName}
                  </span>
                </div>
              </div>

              <div className="pt-3 border-t border-line grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs">
                <div className="flex items-center gap-2 text-ink-muted">
                  <Phone className="w-3.5 h-3.5 text-accent" />
                  <span className="font-medium text-ink">{inquiry.customerPhone}</span>
                </div>
                {inquiry.customerEmail && (
                  <div className="flex items-center gap-2 text-ink-muted">
                    <Mail className="w-3.5 h-3.5 text-accent" />
                    <span className="font-medium text-ink truncate">{inquiry.customerEmail}</span>
                  </div>
                )}
              </div>
            </div>
          </div>

          {/* Requirement Summary */}
          <div className="space-y-2.5">
            <h3 className="text-[11px] font-bold uppercase tracking-wider text-ink-muted">
              Requirement / Message Summary
            </h3>
            <div className="p-5 rounded-2xl border border-line bg-counter space-y-2.5">
              <div className="flex items-center gap-2 text-xs font-bold text-ink">
                <Briefcase className="w-4 h-4 text-accent" />
                <span>Requested Service: {inquiry.serviceName}</span>
              </div>
              <p className="text-xs text-ink-muted leading-relaxed bg-paper p-3.5 rounded-xl border border-line shadow-subtle">
                "{inquiry.messageSummary}"
              </p>
            </div>
          </div>

          {/* Timestamps */}
          <div className="grid grid-cols-2 gap-3.5">
            <div className="p-4 rounded-2xl border border-line bg-paper">
              <span className="text-[10px] font-bold text-ink-subtle uppercase tracking-wider">Created</span>
              <p className="text-xs font-bold text-ink mt-1">{inquiry.createdAt}</p>
            </div>
            <div className="p-4 rounded-2xl border border-line bg-paper">
              <span className="text-[10px] font-bold text-ink-subtle uppercase tracking-wider">Last Contact</span>
              <p className="text-xs font-bold text-ink mt-1">{inquiry.lastContactDate}</p>
            </div>
          </div>

          {/* Internal Operational Notes */}
          <div className="space-y-2.5">
            <div className="flex items-center justify-between">
              <h3 className="text-[11px] font-bold uppercase tracking-wider text-ink-muted">
                Internal Operational Note
              </h3>
              {noteSavedFeedback && (
                <span className="text-[11px] text-accent font-semibold flex items-center gap-1">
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
                className="w-full text-xs p-3.5 rounded-xl border border-line bg-paper focus:border-accent focus:ring-1 focus:ring-accent outline-none resize-none"
              />
              <div className="flex justify-end">
                <Button
                  size="sm"
                  variant="outline"
                  onClick={handleSaveNotes}
                  disabled={isSavingNote}
                  className="text-xs font-semibold text-ink border-line hover:bg-counter gap-1.5 rounded-lg h-9 px-3.5"
                >
                  <Save className="w-3.5 h-3.5 text-accent" />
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
