import React, { useState, useRef } from 'react';
import { useMenuFlyers } from '../../hooks/useMenuFlyers';
import { Button } from '../../components/ui/button';
import { Trash2, AlertCircle, ExternalLink, Loader2, X } from 'lucide-react';
import { cn } from '../../lib/utils';

const MAX_FILE_SIZE = 2 * 1024 * 1024; // 2 MB
const MAX_FILES = 5;
const ALLOWED_EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'webp'];

function formatFileSize(bytes: number): string {
  if (!bytes || bytes === 0) return '0 KB';
  if (bytes >= 1024 * 1024) {
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
  }
  return `${Math.round(bytes / 1024)} KB`;
}

function getExtensionBadgeStyle(ext: string): { label: string; className: string } {
  const cleanExt = (ext || '').toLowerCase().replace('.', '');
  switch (cleanExt) {
    case 'pdf':
      return { label: 'PDF', className: 'bg-red-100 text-red-600 border border-red-200 font-bold' };
    case 'png':
      return { label: 'PNG', className: 'bg-indigo-100 text-indigo-600 border border-indigo-200 font-bold' };
    case 'webp':
      return { label: 'WEBP', className: 'bg-emerald-100 text-emerald-600 border border-emerald-200 font-bold' };
    case 'jpg':
    case 'jpeg':
    default:
      return { label: 'JPG', className: 'bg-sky-100 text-sky-600 border border-sky-200 font-bold' };
  }
}

interface MenuFlyerUploaderProps {
  onClose?: () => void;
}

export function MenuFlyerUploader({ onClose }: MenuFlyerUploaderProps) {
  const { flyers, uploadFlyer, deleteFlyer } = useMenuFlyers();
  const [isDragging, setIsDragging] = useState<boolean>(false);
  const [isUploadingBatch, setIsUploadingBatch] = useState<boolean>(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  const [deletingId, setDeletingId] = useState<string | null>(null);

  const fileInputRef = useRef<HTMLInputElement>(null);

  const handleProcessFiles = async (filesList: FileList | File[]) => {
    setErrorMessage(null);
    const files = Array.from(filesList);
    if (files.length === 0) return;

    const currentCount = flyers.length;
    if (currentCount >= MAX_FILES) {
      setErrorMessage(`Maximum limit of ${MAX_FILES} files reached. Please remove an existing flyer before uploading new ones.`);
      return;
    }

    const availableSlots = MAX_FILES - currentCount;
    const filesToUpload = files.slice(0, availableSlots);
    const overflowCount = files.length - filesToUpload.length;

    const errors: string[] = [];
    const validFiles: File[] = [];

    filesToUpload.forEach((file) => {
      const ext = file.name.split('.').pop()?.toLowerCase() || '';
      if (!ALLOWED_EXTENSIONS.includes(ext)) {
        errors.push(`"${file.name}": Invalid format (.${ext}). Allowed: PDF, PNG, JPG, WEBP.`);
        return;
      }

      if (file.size > MAX_FILE_SIZE) {
        errors.push(`"${file.name}": Exceeds 2 MB limit (${formatFileSize(file.size)}).`);
        return;
      }

      validFiles.push(file);
    });

    if (overflowCount > 0) {
      errors.push(`Only ${availableSlots} more file(s) can be uploaded (Max ${MAX_FILES} total). ${overflowCount} file(s) ignored.`);
    }

    if (validFiles.length === 0) {
      if (errors.length > 0) {
        setErrorMessage(errors.join(' '));
      }
      return;
    }

    setIsUploadingBatch(true);
    let successCount = 0;
    const uploadFailures: string[] = [];

    for (const file of validFiles) {
      try {
        await uploadFlyer(file);
        successCount++;
      } catch (err: any) {
        uploadFailures.push(`"${file.name}": ${err.message || 'Upload failed'}`);
      }
    }

    setIsUploadingBatch(false);

    const summaryMessages = [...errors, ...uploadFailures];
    if (summaryMessages.length > 0) {
      setErrorMessage(
        `${successCount > 0 ? `${successCount} file(s) uploaded successfully. ` : ''}${summaryMessages.join(' ')}`
      );
    }
  };

  const handleFileChange = (e: React.ChangeEvent<HTMLInputElement>) => {
    if (e.target.files && e.target.files.length > 0) {
      handleProcessFiles(e.target.files);
    }
    if (fileInputRef.current) {
      fileInputRef.current.value = '';
    }
  };

  const handleDragOver = (e: React.DragEvent<HTMLDivElement>) => {
    e.preventDefault();
    e.stopPropagation();
    setIsDragging(true);
  };

  const handleDragLeave = (e: React.DragEvent<HTMLDivElement>) => {
    e.preventDefault();
    e.stopPropagation();
    setIsDragging(false);
  };

  const handleDrop = (e: React.DragEvent<HTMLDivElement>) => {
    e.preventDefault();
    e.stopPropagation();
    setIsDragging(false);

    if (e.dataTransfer.files && e.dataTransfer.files.length > 0) {
      handleProcessFiles(e.dataTransfer.files);
    }
  };

  const handleDelete = async (id: string) => {
    setErrorMessage(null);
    setDeletingId(id);
    try {
      await deleteFlyer(id);
    } catch (err: any) {
      setErrorMessage(err.message || 'Failed to delete flyer.');
    } finally {
      setDeletingId(null);
    }
  };

  return (
    <div className="border border-brand-border rounded-2xl bg-white p-5 shadow-subtle space-y-4 animate-in fade-in slide-in-from-top-2 duration-200">
      {/* Top Header Row */}
      <div className="flex items-center justify-between gap-3 flex-wrap">
        <div className="flex items-center gap-3">
          <h3 className="text-base sm:text-lg font-bold text-brand-navy tracking-tight">
            WhatsApp AI Knowledge Base & Documents
          </h3>
          <span className="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-brand-bg text-brand-muted border border-brand-border">
            {flyers.length} / {MAX_FILES} Files
          </span>
        </div>

        {onClose && (
          <button
            type="button"
            onClick={onClose}
            className="p-1.5 rounded-xl text-brand-muted hover:text-brand-navy hover:bg-brand-bg border border-transparent hover:border-brand-border transition-colors"
            title="Close Flyer Section"
          >
            <X className="w-5 h-5" />
          </button>
        )}
      </div>

      {/* Warning/Error Banner */}
      {errorMessage && (
        <div className="flex items-start gap-2.5 p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs animate-in fade-in duration-200">
          <AlertCircle className="w-4 h-4 text-red-600 shrink-0 mt-0.5" />
          <div className="flex-1">
            <span className="font-semibold block">{errorMessage}</span>
          </div>
          <button
            onClick={() => setErrorMessage(null)}
            className="text-red-400 hover:text-red-600 text-xs font-bold"
          >
            ×
          </button>
        </div>
      )}

      {/* Uploader Dropzone Box */}
      <div
        onDragOver={handleDragOver}
        onDragLeave={handleDragLeave}
        onDrop={handleDrop}
        className={cn(
          'border-2 border-dashed rounded-2xl p-6 sm:p-8 text-center transition-all duration-200 bg-slate-50/40',
          isDragging
            ? 'border-brand-primary bg-brand-primary/5 ring-4 ring-brand-primary/10'
            : 'border-slate-200 hover:border-brand-primary/50'
        )}
      >
        <input
          type="file"
          ref={fileInputRef}
          onChange={handleFileChange}
          accept=".pdf,.png,.jpg,.jpeg,.webp"
          multiple
          className="hidden"
        />

        <div className="flex flex-col items-center justify-center space-y-2">
          <p className="text-sm sm:text-base font-semibold text-brand-navy">
            Drop files to upload
          </p>
          <span className="text-xs text-brand-muted">or</span>

          <Button
            type="button"
            variant="outline"
            disabled={isUploadingBatch || flyers.length >= MAX_FILES}
            onClick={() => fileInputRef.current?.click()}
            className="mt-1 border-brand-primary text-brand-primary hover:bg-brand-primary/10 font-bold px-6 text-xs h-9 rounded-xl gap-2"
          >
            {isUploadingBatch ? (
              <>
                <Loader2 className="w-4 h-4 animate-spin" />
                <span>Uploading Files...</span>
              </>
            ) : (
              <span>Select Files</span>
            )}
          </Button>

          <p className="text-[11px] sm:text-xs text-brand-muted pt-2">
            Supported formats: <span className="font-medium text-brand-slate">PDF, PNG, JPG, WEBP</span> • Max {MAX_FILES} files • Up to 2 MB each
          </p>
        </div>
      </div>

      {/* Attached Documents Section */}
      <div className="pt-1">
        <h4 className="text-xs font-bold text-brand-slate tracking-wide mb-3">
          Attached Documents for WhatsApp AI Parser:
        </h4>

        {flyers.length === 0 ? (
          <div className="p-4 rounded-xl bg-brand-bg/50 border border-brand-border text-center text-xs text-brand-muted">
            No menu flyers or documents attached yet. Click "Select Files" above to upload images or PDFs (multi-select supported).
          </div>
        ) : (
          <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-3">
            {flyers.map((flyer) => {
              const badge = getExtensionBadgeStyle(flyer.extension);
              const isDeletingThis = deletingId === flyer.id;

              return (
                <div
                  key={flyer.id}
                  className="flex items-center justify-between p-3 rounded-xl bg-slate-50/80 border border-brand-border hover:border-slate-300 hover:bg-white transition-all shadow-xs"
                >
                  <div className="flex items-center gap-3 min-w-0 pr-2">
                    {/* Badge */}
                    <div
                      className={cn(
                        'w-10 h-10 rounded-lg flex items-center justify-center text-[11px] shrink-0',
                        badge.className
                      )}
                    >
                      {badge.label}
                    </div>

                    {/* Name & Size */}
                    <div className="min-w-0">
                      <p
                        className="text-xs font-bold text-brand-navy truncate max-w-[160px] sm:max-w-[140px]"
                        title={flyer.originalName}
                      >
                        {flyer.originalName}
                      </p>
                      <p className="text-[11px] text-brand-muted mt-0.5">
                        {formatFileSize(flyer.fileSize)}
                      </p>
                    </div>
                  </div>

                  {/* Actions */}
                  <div className="flex items-center gap-1 shrink-0">
                    {flyer.fileUrl && (
                      <a
                        href={flyer.fileUrl}
                        target="_blank"
                        rel="noreferrer"
                        className="p-1.5 text-brand-muted hover:text-brand-navy hover:bg-brand-bg rounded-lg transition-colors"
                        title="View Document"
                      >
                        <ExternalLink className="w-4 h-4" />
                      </a>
                    )}

                    <button
                      type="button"
                      disabled={isDeletingThis}
                      onClick={() => handleDelete(flyer.id)}
                      className="p-1.5 text-slate-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors disabled:opacity-50"
                      title="Delete Document"
                    >
                      {isDeletingThis ? (
                        <Loader2 className="w-4 h-4 animate-spin text-red-500" />
                      ) : (
                        <Trash2 className="w-4 h-4" />
                      )}
                    </button>
                  </div>
                </div>
              );
            })}
          </div>
        )}
      </div>
    </div>
  );
}
