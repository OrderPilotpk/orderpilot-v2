import { useState } from 'react';
import { useCatalog } from '../../hooks/useCatalog';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import { Button } from '../../components/ui/button';
import { formatPKR } from '../../lib/utils';
import { Download, UploadCloud, CheckCircle2, FileText, ArrowRight, ArrowLeft } from 'lucide-react';

interface CSVImportDialogProps {
  isOpen: boolean;
  onClose: () => void;
}

const sampleCSVRows = [
  { name: 'Jalapeno Popper Burger', category: 'Burgers', price: 780, description: 'Cream cheese stuffed jalapenos with beef patty', aliases: 'popper, jalapeno burger' },
  { name: 'Garlic Mayo Fries', category: 'Sides & Fries', price: 350, description: 'Crisp fries with thick garlic mayo swirl', aliases: 'garlic chips, mayo fries' },
  { name: 'Oreo Milkshake 400ml', category: 'Beverages', price: 380, description: 'Thick blended vanilla ice cream and crushed Oreos', aliases: 'oreo shake' },
];

export function CSVImportDialog({ isOpen, onClose }: CSVImportDialogProps) {
  const { bulkImport } = useCatalog();
  const [step, setStep] = useState<1 | 2 | 3 | 4>(1);
  const [fileName, setFileName] = useState('Burger_House_Hyd_Menu.csv');
  const [isImporting, setIsImporting] = useState(false);

  // Generate downloadable sample CSV template
  const handleDownloadTemplate = () => {
    const csvContent =
      'Name,Category,Price,Description,Aliases,Ingredients,SpiceLevel,DietaryType,ServingSize,PrepTime\n' +
      'Gourmet Beef Burger,Burgers,850,Prime beef with cheddar,smash beef;burger,Beef;Cheese;Brioche,mild,halal,1 Person,15\n' +
      'Crispy Zinger Fillet,Burgers,690,Crispy spicy chicken breast,zinger;crispy,Chicken;Bun;Mayo,hot,halal,1 Person,12\n' +
      'Cheesy Loaded Fries,Sides & Fries,490,Cheddar queso with jalapenos,cheese fries,Potatoes;Cheddar,medium,vegetarian,2 Persons,10\n';

    const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.setAttribute('download', 'orderpilot_menu_template.csv');
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
  };

  const handleStartImport = async () => {
    setIsImporting(true);
    await bulkImport(
      sampleCSVRows.map((r) => ({
        name: r.name,
        categoryId: 'cat_burgers',
        categoryName: r.category,
        price: r.price,
        description: r.description,
        isAvailable: true,
        imageUrl: 'https://images.unsplash.com/photo-1568901346375-23c9450c58cd?w=400&auto=format&fit=crop&q=80',
        aiDetails: {
          aliases: r.aliases.split(',').map((s) => s.trim()),
          ingredients: ['Fresh Ingredients', 'House Spices'],
          spiceLevel: 'medium',
          dietaryType: 'halal',
          servingSize: '1 Person',
          prepTimeMinutes: 15,
          variants: [],
          addOns: [],
        },
      }))
    );
    setIsImporting(false);
    setStep(4);
  };

  const handleClose = () => {
    setStep(1);
    onClose();
  };

  return (
    <Dialog open={isOpen} onOpenChange={(open) => !open && handleClose()}>
      <DialogContent className="max-w-xl">
        <DialogHeader>
          <DialogTitle>Import Menu via CSV</DialogTitle>
          <p className="text-xs text-brand-muted">
            Step {step} of 4: {step === 1 && 'Download Template'}
            {step === 2 && 'Upload CSV'}
            {step === 3 && 'Preview & Validate'}
            {step === 4 && 'Import Complete'}
          </p>
        </DialogHeader>

        {/* STEP 1: Download Template */}
        {step === 1 && (
          <div className="space-y-4 py-2">
            <div className="p-6 border border-brand-border rounded-xl bg-brand-bg/50 space-y-3">
              <div className="flex items-center gap-3">
                <div className="p-3 rounded-xl bg-brand-primary-light text-brand-primary shrink-0">
                  <Download className="w-5 h-5" />
                </div>
                <div>
                  <h4 className="font-bold text-sm text-brand-navy">
                    Download Official OrderPilot CSV Template
                  </h4>
                  <p className="text-xs text-brand-muted mt-0.5">
                    Includes columns for Item Name, Price (PKR), Category, Description, and AI Aliases.
                  </p>
                </div>
              </div>

              <div className="pt-2 flex justify-start">
                <Button
                  variant="outline"
                  size="sm"
                  onClick={handleDownloadTemplate}
                  className="gap-2 text-xs font-semibold bg-white"
                >
                  <Download className="w-3.5 h-3.5" />
                  <span>Download orderpilot_menu_template.csv</span>
                </Button>
              </div>
            </div>

            <div className="flex justify-end pt-2">
              <Button onClick={() => setStep(2)} className="gap-2">
                <span>Continue to Upload</span>
                <ArrowRight className="w-4 h-4" />
              </Button>
            </div>
          </div>
        )}

        {/* STEP 2: Upload CSV */}
        {step === 2 && (
          <div className="space-y-4 py-2">
            <div className="p-8 border-2 border-dashed border-brand-border rounded-xl text-center bg-brand-bg/40 hover:bg-brand-bg/80 transition-colors cursor-pointer">
              <UploadCloud className="w-10 h-10 text-brand-primary mx-auto mb-3" />
              <h4 className="text-sm font-semibold text-brand-navy">
                Drag and drop your filled CSV file here
              </h4>
              <p className="text-xs text-brand-muted mt-1">
                Standard .csv file format accepted
              </p>
              <div className="mt-4">
                <Button size="sm" variant="outline" type="button">
                  Browse Files
                </Button>
              </div>
            </div>

            <div className="p-3 rounded-lg border border-brand-border bg-white flex items-center justify-between text-xs">
              <div className="flex items-center gap-2">
                <FileText className="w-4 h-4 text-brand-primary" />
                <span className="font-semibold text-brand-navy">{fileName}</span>
                <span className="text-brand-muted">(3 items ready)</span>
              </div>
              <span className="text-status-success-text font-bold">Valid Format</span>
            </div>

            <div className="flex justify-between pt-2">
              <Button variant="outline" onClick={() => setStep(1)} className="gap-1.5">
                <ArrowLeft className="w-4 h-4" />
                <span>Back</span>
              </Button>
              <Button onClick={() => setStep(3)} className="gap-2">
                <span>Preview & Validate</span>
                <ArrowRight className="w-4 h-4" />
              </Button>
            </div>
          </div>
        )}

        {/* STEP 3: Preview & Validate */}
        {step === 3 && (
          <div className="space-y-4 py-2">
            <div className="flex items-center justify-between">
              <p className="text-xs text-brand-muted">
                Validation passed: 3 items parsed successfully.
              </p>
              <span className="text-xs font-semibold px-2 py-0.5 rounded-full bg-status-success-bg text-status-success-text">
                All Rows Valid
              </span>
            </div>

            <div className="border border-brand-border rounded-xl overflow-hidden text-xs bg-white">
              <div className="grid grid-cols-3 bg-brand-bg p-2.5 font-bold text-brand-navy border-b border-brand-border">
                <span>Item Name</span>
                <span>Category</span>
                <span className="text-right">Price (PKR)</span>
              </div>
              {sampleCSVRows.map((r, i) => (
                <div
                  key={i}
                  className="grid grid-cols-3 p-2.5 border-b border-brand-border/40 last:border-0 items-center"
                >
                  <span className="font-semibold text-brand-navy">{r.name}</span>
                  <span className="text-brand-muted">{r.category}</span>
                  <span className="text-right font-bold text-brand-primary">
                    {formatPKR(r.price)}
                  </span>
                </div>
              ))}
            </div>

            <div className="flex justify-between pt-2">
              <Button variant="outline" onClick={() => setStep(2)}>
                Back
              </Button>
              <Button
                onClick={handleStartImport}
                disabled={isImporting}
                className="font-bold gap-2"
              >
                <span>{isImporting ? 'Importing...' : 'Confirm & Complete Import'}</span>
              </Button>
            </div>
          </div>
        )}

        {/* STEP 4: Import Complete */}
        {step === 4 && (
          <div className="text-center py-6 space-y-4">
            <div className="w-14 h-14 rounded-full bg-status-success-bg text-status-success flex items-center justify-center mx-auto">
              <CheckCircle2 className="w-8 h-8" />
            </div>
            <div>
              <h3 className="text-lg font-bold text-brand-navy">
                Import Complete!
              </h3>
              <p className="text-xs text-brand-muted max-w-sm mx-auto mt-1">
                3 new menu items have been added to your catalog and indexed for WhatsApp AI ordering.
              </p>
            </div>
            <Button onClick={handleClose} className="w-full max-w-xs mx-auto">
              Done
            </Button>
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}
