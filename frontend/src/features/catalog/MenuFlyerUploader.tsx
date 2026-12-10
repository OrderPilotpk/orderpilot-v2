import React, { useState, useRef } from 'react';
import { ModuleLockNotice } from '../../components/shared/ModuleLockNotice';
import { useMenuFlyers } from '../../hooks/useMenuFlyers';
import { Button } from '../../components/ui/button';
import { Trash2, AlertCircle, ExternalLink, Loader2, X, FileText } from 'lucide-react';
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
      return { label: 'PDF', className: 'bg-danger-soft text-danger border border-danger/30 font-bold' };
    case 'png':
      return { label: 'PNG', className: 'bg-counter text-ink border border-line font-bold' };
    case 'webp':
      return { label: 'WEBP', className: 'bg-accent-soft text-accent border border-accent/30 font-bold' };
    case 'jpg':
    case 'jpeg':
    default:
      return { label: 'JPG', className: 'bg-counter text-ink border border-line font-bold' };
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
    <div className="border border-line rounded-2xl bg-paper p-6 sm:p-7 space-y-5 animate-in fade-in slide-in-from-top-2 duration-200">
      <ModuleLockNotice feature="menu_flyer_processing" />
      {/* Top Header Row */}
      <div className="flex items-center justify-between gap-3 flex-wrap">
        <div className="flex items-center gap-3">
          <h3 className="text-base sm:text-lg font-bold text-ink tracking-tight flex items-center gap-2">
            <FileText className="w-5 h-5 text-accent" />
            WhatsApp AI Knowledge Base & Documents
          </h3>
          <span className="px-2.5 py-0.5 rounded-full text-xs font-semibold bg-accent-soft text-accent border border-accent/30">
            {flyers.length} / {MAX_FILES} Files
          </span>
        </div>

        {onClose && (
          <button
            type="button"
            onClick={onClose}
            className="p-2 rounded-lg text-ink-subtle hover:text-ink hover:bg-counter transition-colors"
            title="Close Flyer Section"
          >
            <X className="w-5 h-5" />
          </button>
        )}
      </div>

      {/* Warning/Error Banner */}
      {errorMessage && (
        <div className="flex items-start gap-2.5 p-3.5 rounded-xl bg-danger-soft border border-danger/30 text-danger text-xs animate-in fade-in duration-200">
          <AlertCircle className="w-4 h-4 text-danger shrink-0 mt-0.5" />
          <div className="flex-1">
            <span className="font-semibold block">{errorMessage}</span>
          </div>
          <button
            onClick={() => setErrorMessage(null)}
            className="text-danger hover:text-danger text-xs font-bold"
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
          'border-2 border-dashed rounded-2xl p-6 sm:p-8 text-center transition-colors duration-200 bg-counter',
          isDragging
            ? 'border-accent bg-accent-soft/30 ring-4 ring-accent/10'
            : 'border-line hover:border-accent/50'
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
          <p className="text-sm sm:text-base font-bold text-ink">
            Drop files to upload
          </p>
          <span className="text-xs text-ink-subtle">or</span>

          <Button
            type="button"
            variant="outline"
            disabled={isUploadingBatch || flyers.length >= MAX_FILES}
            onClick={() => fileInputRef.current?.click()}
            className="mt-1 border-accent text-accent hover:bg-accent-soft font-semibold px-6 text-xs h-10 rounded-xl gap-2"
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

          <p className="text-xs text-ink-subtle pt-2">
            Supported formats: <span className="font-medium text-ink">PDF, PNG, JPG, WEBP</span> • Max {MAX_FILES} files • Up to 2 MB each
          </p>
        </div>
      </div>

      {/* Attached Documents Section */}
      <div className="pt-1">
        <h4 className="text-xs font-bold text-ink-muted mb-3">
          Attached Documents for WhatsApp AI Parser:
        </h4>

        {flyers.length === 0 ? (
          <div className="p-6 rounded-2xl bg-counter border border-line text-center text-xs text-ink-subtle">
            No menu flyers or documents attached yet. Click "Select Files" above to upload images or PDFs (multi-select supported).
          </div>
        ) : (
          <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-3.5">
            {flyers.map((flyer) => {
              const badge = getExtensionBadgeStyle(flyer.extension);
              const isImage =
                ['png', 'jpg', 'jpeg', 'webp'].includes(
                  (flyer.extension || '').toLowerCase()
                ) || flyer.mimeType?.startsWith('image/');
              const isDeletingThis = deletingId === flyer.id;

              return (
                <div
                  key={flyer.id}
                  className="flex items-center justify-between p-3.5 rounded-2xl bg-paper border border-line hover:border-line-strong transition-colors"
                >
                  <div className="flex items-center gap-3 min-w-0 pr-2">

                    {/* File Thumbnail */}
                    <div
                      className={cn(
                        'relative w-20 h-20 rounded-xl overflow-hidden',
                        'flex items-center justify-center  shrink-0',
                        badge.className
                      )}
                    >
                      {badge.label}

                      {isImage && flyer.fileUrl && (
                        <a
                          href={flyer.fileUrl}
                          target="_blank"
                          rel="noopener noreferrer"
                          className="absolute inset-0"
                          title="View full image"
                        >
                          <img
                            src={flyer.fileUrl}
                            alt={flyer.originalName}
                            loading="lazy"
                            className="w-full h-full object-cover"
                            onError={(e) => {
                              e.currentTarget.style.display = 'none';
                            }}
                          />
                        </a>
                      )}
                    </div>

                    {/* Name & Size */}
                    <div className="min-w-0">
                      <p
                        className="text-xs font-bold text-ink truncate max-w-[160px] sm:max-w-[140px]"
                        title={flyer.originalName}
                      >
                        {flyer.originalName}
                      </p>
                      <p className="text-xs text-ink-subtle mt-0.5">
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
                        className="p-1.5 text-ink-subtle hover:text-ink hover:bg-counter rounded-lg transition-colors"
                        title="View Document"
                      >
                        <ExternalLink className="w-4 h-4" />
                      </a>
                    )}

                    <button
                      type="button"
                      disabled={isDeletingThis}
                      onClick={() => handleDelete(flyer.id)}
                      className="p-1.5 text-ink-subtle hover:text-danger hover:bg-danger-soft rounded-lg transition-colors disabled:opacity-50"
                      title="Delete Document"
                    >
                      {isDeletingThis ? (
                        <Loader2 className="w-4 h-4 animate-spin text-danger" />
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
