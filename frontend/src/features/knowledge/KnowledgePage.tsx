import { useState } from 'react';
import { useKnowledge } from '../../hooks/useKnowledge';
import { Button } from '../../components/ui/button';
import { Card, CardHeader, CardTitle, CardContent } from '../../components/ui/card';
import { Input } from '../../components/ui/input';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import {
  Plus,
  HelpCircle,
  FileText,
  UploadCloud,
  Trash2,
  Globe,
  RefreshCw,
  Store,
  Clock,
  MapPin,
  DollarSign,
  CreditCard,
  Phone,
  Check,
  CheckCircle2,
} from 'lucide-react';

import { useWorkspaceStore } from '../../store/workspace.store';

export function KnowledgePage() {
  const { faqs, files, createFAQ, deleteFAQ, uploadFile, deleteFile } = useKnowledge();
  const { currentWorkspace } = useWorkspaceStore();

  // FAQ Modal
  const [faqModalOpen, setFaqModalOpen] = useState(false);
  const [newQuestion, setNewQuestion] = useState('');
  const [newAnswer, setNewAnswer] = useState('');
  const [newCategory, setNewCategory] = useState('Delivery');

  // Website sync state
  const defaultUrl = `https://${currentWorkspace.slug || 'business'}.pk`;

  const [websiteUrl, setWebsiteUrl] = useState(defaultUrl);
  const [isSyncingWeb, setIsSyncingWeb] = useState(false);
  const [webSyncedTime, setWebSyncedTime] = useState('Today at 12:40 PM');

  // Additional instructions state
  const [instructions, setInstructions] = useState(
    'Keep replies short and friendly.\nUse Roman Urdu when the customer writes in Roman Urdu.\nNever promise an unavailable item or variant.\nConfirm delivery address before asking for order confirmation.'
  );
  const [savedInstructions, setSavedInstructions] = useState(false);

  const handleCreateFAQ = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!newQuestion.trim() || !newAnswer.trim()) return;
    await createFAQ({
      category: newCategory,
      question: newQuestion,
      answer: newAnswer,
      isActive: true,
    });
    setNewQuestion('');
    setNewAnswer('');
    setFaqModalOpen(false);
  };

  const handleSimulateUpload = async () => {
    await uploadFile({
      filename: `${currentWorkspace.slug}_document_${Date.now().toString().slice(-4)}.pdf`,
      fileSize: 520000,
      fileType: 'PDF Document',
    });
  };

  const handleSyncWebsite = () => {
    setIsSyncingWeb(true);
    setTimeout(() => {
      setIsSyncingWeb(false);
      setWebSyncedTime('Just now');
    }, 800);
  };

  const handleSaveInstructions = () => {
    setSavedInstructions(true);
    setTimeout(() => setSavedInstructions(false), 2500);
  };

  return (
    <div className="space-y-6 max-w-5xl">
      {/* Header */}
      <div>
        <h1 className="text-2xl font-bold tracking-tight text-brand-navy">
          Knowledge
        </h1>
        <p className="text-xs sm:text-sm text-brand-muted mt-1">
          Teach OrderPilot what it should know about your business.
        </p>
      </div>

      {/* 1. Business Information */}
      <Card className="p-5 space-y-4">
        <div className="flex items-center justify-between pb-3 border-b border-brand-border">
          <div className="flex items-center gap-2">
            <Store className="w-5 h-5 text-brand-primary" />
            <CardTitle>Business Information</CardTitle>
          </div>
          <span className="text-xs text-brand-muted font-medium">Ground Truth Data</span>
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-4 text-xs">
          <div className="p-3 rounded-xl bg-brand-bg/60 border border-brand-border space-y-1">
            <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
              <Clock className="w-3.5 h-3.5 text-brand-primary" />
              Opening Hours
            </span>
            <p className="font-semibold text-brand-navy">1:00 PM – 2:00 AM Daily</p>
          </div>

          <div className="p-3 rounded-xl bg-brand-bg/60 border border-brand-border space-y-1">
            <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
              <MapPin className="w-3.5 h-3.5 text-brand-primary" />
              Store Address
            </span>
            <p className="font-semibold text-brand-navy truncate">
              {currentWorkspace.address}
            </p>
          </div>

          <div className="p-3 rounded-xl bg-brand-bg/60 border border-brand-border space-y-1">
            <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
              <DollarSign className="w-3.5 h-3.5 text-brand-primary" />
              Delivery Charges & Minimum
            </span>
            <p className="font-semibold text-brand-navy">
              {currentWorkspace.currency} {currentWorkspace.deliveryFee ?? 150} (Min. Order {currentWorkspace.currency} {currentWorkspace.minOrder ?? 500})
            </p>
          </div>

          <div className="p-3 rounded-xl bg-brand-bg/60 border border-brand-border space-y-1 sm:col-span-2">
            <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
              <MapPin className="w-3.5 h-3.5 text-brand-primary" />
              Delivery / Service Areas
            </span>
            <p className="font-semibold text-brand-navy">
              {currentWorkspace.city} coverage ({currentWorkspace.area} and surrounding commercial & residential zones)
            </p>
          </div>

          <div className="p-3 rounded-xl bg-brand-bg/60 border border-brand-border space-y-1">
            <span className="text-[10px] font-bold uppercase tracking-wider text-brand-muted flex items-center gap-1">
              <CreditCard className="w-3.5 h-3.5 text-brand-primary" />
              Payment Methods
            </span>
            <p className="font-semibold text-brand-navy">Cash on Delivery (COD), JazzCash, EasyPaisa</p>
          </div>
        </div>
      </Card>

      {/* 2. Files (PDF, DOCX, TXT) */}
      <Card className="p-5 space-y-4">
        <div className="flex items-center justify-between pb-3 border-b border-brand-border">
          <div className="flex items-center gap-2">
            <FileText className="w-5 h-5 text-brand-primary" />
            <CardTitle>Files ({files.length})</CardTitle>
          </div>
          <Button size="sm" variant="outline" onClick={handleSimulateUpload} className="text-xs gap-1.5">
            <UploadCloud className="w-3.5 h-3.5 text-brand-primary" />
            <span>Upload Document</span>
          </Button>
        </div>

        <p className="text-xs text-brand-muted">
          Upload PDF, DOCX, or TXT documents such as catering menus, policy sheets, or ingredients info.
        </p>

        <div className="border border-brand-border rounded-xl bg-white overflow-x-auto shadow-subtle">
          <table className="w-full text-xs text-left">
            <thead className="bg-brand-bg text-brand-muted uppercase font-semibold border-b border-brand-border">
              <tr>
                <th className="p-3.5">File Name</th>
                <th className="p-3.5">Type</th>
                <th className="p-3.5">Size</th>
                <th className="p-3.5">Status</th>
                <th className="p-3.5">Uploaded On</th>
                <th className="p-3.5 text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-brand-border">
              {files.map((file) => (
                <tr key={file.id} className="hover:bg-brand-bg/40 transition-colors">
                  <td className="p-3.5 font-semibold text-brand-navy flex items-center gap-2">
                    <FileText className="w-4 h-4 text-brand-primary shrink-0" />
                    <span>{file.filename}</span>
                  </td>
                  <td className="p-3.5 text-brand-muted">{file.fileType}</td>
                  <td className="p-3.5 text-brand-muted">
                    {(file.fileSize / 1024 / 1024).toFixed(2)} MB
                  </td>
                  <td className="p-3.5">
                    <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-status-success-text capitalize">
                      <CheckCircle2 className="w-3 h-3" />
                      {file.status}
                    </span>
                  </td>
                  <td className="p-3.5 text-brand-muted">{file.uploadedAt}</td>
                  <td className="p-3.5 text-right">
                    <button
                      onClick={() => deleteFile(file.id)}
                      className="p-1 text-brand-muted hover:text-status-danger transition-colors"
                      title="Remove file"
                    >
                      <Trash2 className="w-4 h-4" />
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>

      {/* 3. Website */}
      <Card className="p-5 space-y-4">
        <div className="flex items-center justify-between pb-3 border-b border-brand-border">
          <div className="flex items-center gap-2">
            <Globe className="w-5 h-5 text-brand-primary" />
            <CardTitle>Website</CardTitle>
          </div>
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-12 gap-3 items-center">
          <div className="sm:col-span-8">
            <label className="text-xs font-semibold text-brand-slate uppercase block mb-1.5">
              Website URL
            </label>
            <Input
              value={websiteUrl}
              onChange={(e) => setWebsiteUrl(e.target.value)}
              placeholder="https://yourwebsite.pk"
            />
          </div>
          <div className="sm:col-span-4 flex sm:items-end pt-5 sm:pt-0 gap-2">
            <Button
              onClick={handleSyncWebsite}
              disabled={isSyncingWeb}
              className="font-bold text-xs gap-1.5 w-full sm:w-auto"
            >
              <RefreshCw className={`w-3.5 h-3.5 ${isSyncingWeb ? 'animate-spin' : ''}`} />
              <span>{isSyncingWeb ? 'Syncing...' : 'Resync Website'}</span>
            </Button>
          </div>
        </div>

        <div className="flex items-center justify-between p-3 rounded-xl bg-brand-bg border border-brand-border text-xs">
          <span className="text-brand-muted">Status: <strong className="text-status-success-text font-semibold">Synced</strong></span>
          <span className="text-brand-muted">Last synced: <strong className="text-brand-navy font-semibold">{webSyncedTime}</strong></span>
        </div>
      </Card>

      {/* 4. FAQs */}
      <Card className="p-5 space-y-4">
        <div className="flex items-center justify-between pb-3 border-b border-brand-border">
          <div className="flex items-center gap-2">
            <HelpCircle className="w-5 h-5 text-brand-primary" />
            <CardTitle>FAQs ({faqs.length})</CardTitle>
          </div>
          <Button size="sm" onClick={() => setFaqModalOpen(true)} className="gap-1.5 font-bold text-xs">
            <Plus className="w-3.5 h-3.5" />
            <span>Add FAQ</span>
          </Button>
        </div>

        <div className="border border-brand-border rounded-xl divide-y divide-brand-border bg-white shadow-subtle overflow-hidden">
          {faqs.map((faq) => (
            <div key={faq.id} className="p-4 hover:bg-brand-bg/40 transition-colors flex items-start justify-between gap-4">
              <div className="space-y-1 max-w-3xl">
                <div className="flex items-center gap-2">
                  <span className="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-brand-bg border text-brand-slate">
                    {faq.category}
                  </span>
                  <h4 className="font-bold text-sm text-brand-navy">
                    {faq.question}
                  </h4>
                </div>
                <p className="text-xs text-brand-slate whitespace-pre-line leading-relaxed pl-1">
                  {faq.answer}
                </p>
              </div>

              <div className="flex items-center gap-2 shrink-0">
                <span className="text-[11px] font-semibold text-status-success-text px-2 py-0.5 rounded-full bg-status-success-bg">
                  Active
                </span>
                <button
                  onClick={() => deleteFAQ(faq.id)}
                  className="p-1.5 text-brand-muted hover:text-status-danger transition-colors"
                  title="Delete FAQ"
                >
                  <Trash2 className="w-4 h-4" />
                </button>
              </div>
            </div>
          ))}
        </div>
      </Card>

      {/* 5. Additional Instructions */}
      <Card className="p-5 space-y-3">
        <div className="flex items-center justify-between pb-2 border-b border-brand-border">
          <CardTitle>Additional Instructions</CardTitle>
          {savedInstructions && (
            <span className="inline-flex items-center gap-1 text-xs font-semibold text-status-success-text">
              <Check className="w-3.5 h-3.5" />
              Saved
            </span>
          )}
        </div>

        <p className="text-xs text-brand-muted">
          Short, specific rules for WhatsApp AI personality and behavior.
        </p>

        <textarea
          rows={4}
          value={instructions}
          onChange={(e) => setInstructions(e.target.value)}
          placeholder={`Keep replies short and friendly.\nUse Roman Urdu when the customer writes in Roman Urdu.\nNever promise an unavailable item.`}
          className="w-full text-xs p-3 rounded-xl border border-brand-border outline-none focus:border-brand-primary focus:ring-1 focus:ring-brand-primary font-mono text-brand-slate leading-relaxed"
        />

        <div className="flex justify-end pt-1">
          <Button onClick={handleSaveInstructions} size="sm" className="font-bold text-xs">
            Save Instructions
          </Button>
        </div>
      </Card>

      {/* Add Custom FAQ Modal */}
      <Dialog open={faqModalOpen} onOpenChange={setFaqModalOpen}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>Add FAQ</DialogTitle>
          </DialogHeader>

          <form onSubmit={handleCreateFAQ} className="space-y-4">
            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Topic Category
              </label>
              <select
                value={newCategory}
                onChange={(e) => setNewCategory(e.target.value)}
                className="w-full text-xs h-9 rounded-lg border border-brand-border bg-white px-2.5 outline-none"
              >
                <option value="Delivery">Delivery & Areas</option>
                <option value="Timing">Opening & Closing Timing</option>
                <option value="Payment">Payment Methods (COD/JazzCash)</option>
                <option value="Food & Taste">Food Ingredients & Taste</option>
              </select>
            </div>

            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Question
              </label>
              <Input
                value={newQuestion}
                onChange={(e) => setNewQuestion(e.target.value)}
                placeholder="e.g. Do you deliver in Latifabad Unit 7?"
                required
              />
            </div>

            <div className="space-y-1">
              <label className="text-xs font-semibold uppercase text-brand-slate">
                Answer
              </label>
              <textarea
                rows={3}
                value={newAnswer}
                onChange={(e) => setNewAnswer(e.target.value)}
                placeholder="e.g. Yes. Delivery charge is PKR 150."
                className="w-full text-xs p-2.5 rounded-lg border border-brand-border outline-none focus:border-brand-primary"
                required
              />
            </div>

            <div className="pt-2 flex justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setFaqModalOpen(false)}>
                Cancel
              </Button>
              <Button type="submit" className="font-bold">
                Save FAQ
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
