import { useState } from 'react';
import { useEcommerce } from '../../hooks/useEcommerce';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import { Button } from '../../components/ui/button';
import { formatPKR } from '../../lib/utils';
import {
  Download,
  UploadCloud,
  CheckCircle2,
  FileText,
  ArrowRight,
  ArrowLeft,
} from 'lucide-react';

interface ProductCsvImportModalProps {
  isOpen: boolean;
  onClose: () => void;
}

interface ParsedProductRow {
  name: string;
  category: string;
  description: string;
  price: number;
  sku: string;
  stock: number;
  image_url: string;
  active: boolean;
  isValid: boolean;
  error?: string;
}

const sampleCSVRows: ParsedProductRow[] = [
  {
    name: 'Washed Vintage Denim Jacket',
    category: 'Hoodies & Sweatshirts',
    description: '14oz Japanese cotton denim jacket with antique brass buttons',
    price: 4990,
    sku: 'UC-JKT-DNM',
    stock: 25,
    image_url: 'https://images.unsplash.com/photo-1576995853123-5a10305d93c0?w=400&auto=format&fit=crop&q=80',
    active: true,
    isValid: true,
  },
  {
    name: 'Heavy Ribbed Beanie Hat',
    category: 'Bags & Accessories',
    description: 'Warm acrylic knit cuff beanie with embroidered UrbanCart icon',
    price: 950,
    sku: 'UC-ACC-BNI',
    stock: 50,
    image_url: 'https://images.unsplash.com/photo-1576871337622-98d48d1cf531?w=400&auto=format&fit=crop&q=80',
    active: true,
    isValid: true,
  },
  {
    name: 'Striped Oxford Casual Shirt',
    category: 'T-Shirts',
    description: 'Crisp button-down long sleeve shirt in classic navy stripe',
    price: 2490,
    sku: 'UC-SHT-STR',
    stock: 30,
    image_url: 'https://images.unsplash.com/photo-1596755094514-f87e34085b2c?w=400&auto=format&fit=crop&q=80',
    active: true,
    isValid: true,
  },
];

export function ProductCsvImportModal({
  isOpen,
  onClose,
}: ProductCsvImportModalProps) {
  const { bulkImportProducts } = useEcommerce();
  const [step, setStep] = useState<1 | 2 | 3 | 4>(1);
  const [fileName] = useState('UrbanCart_Products_Catalog.csv');
  const [isImporting, setIsImporting] = useState(false);

  // Template download
  const handleDownloadTemplate = () => {
    const csvContent =
      'name,category,description,price,sku,stock,image_url,active\n' +
      'Heavyweight Oversized Fleece Hoodie,Hoodies & Sweatshirts,380 GSM combed cotton fleece with dropped shoulders,3490,UC-HD-BLK,45,https://images.unsplash.com/photo-1556905055-8f358a7a47b2,TRUE\n' +
      'Essential Drop-Shoulder Boxy Tee,T-Shirts,Heavyweight 220 GSM ring-spun cotton tee,1650,UC-TEE-WHT,80,https://images.unsplash.com/photo-1521572267360-ee0c2909d518,TRUE\n' +
      'Relaxed Fit Pleated Chino Pants,Trousers & Chinos,Pleated stretch twill casual trousers,2890,UC-CH-KHK,28,https://images.unsplash.com/photo-1473966968600-fa801b869a1a,TRUE\n';

    const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.setAttribute('download', 'orderpilot_ecommerce_products_template.csv');
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
  };

  const handleStartImport = async () => {
    setIsImporting(true);
    await bulkImportProducts(
      sampleCSVRows.map((r) => ({
        name: r.name,
        category: r.category,
        description: r.description,
        price: r.price,
        sku: r.sku,
        stock: r.stock,
        imageUrl: r.image_url,
        isActive: r.active,
        variants: [
          { id: `v_csv_1`, name: 'Size', value: 'M', available: true },
          { id: `v_csv_2`, name: 'Size', value: 'L', available: true },
        ],
        aiDetails: {
          aliases: [r.name.toLowerCase(), r.category.toLowerCase()],
          keyFacts: ['Imported via bulk CSV catalog'],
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
      <DialogContent className="max-w-2xl p-0 overflow-hidden rounded-2xl">
        {/* Header */}
        <DialogHeader className="p-6 sm:p-8 pb-4 border-b border-slate-200/80 bg-white">
          <div className="flex items-center justify-between">
            <div>
              <DialogTitle className="text-xl font-bold text-slate-900">
                Import Products Catalog (CSV)
              </DialogTitle>
              <p className="text-xs text-slate-500 mt-1">
                Bulk upload products, prices, SKUs, and inventory directly from a spreadsheet.
              </p>
            </div>
            {/* Step Counter */}
            <div className="text-xs font-semibold px-3 py-1 rounded-full bg-slate-100 text-slate-700 border border-slate-200">
              Step {step} of 4
            </div>
          </div>
        </DialogHeader>

        {/* Wizard Steps */}
        <div className="p-6 sm:p-8 space-y-6">
          {/* STEP 1: Download Template */}
          {step === 1 && (
            <div className="space-y-4">
              <div className="p-4 rounded-xl border border-blue-200 bg-blue-50/50 flex items-start gap-3">
                <FileText className="w-5 h-5 text-blue-600 shrink-0 mt-0.5" />
                <div className="text-xs text-blue-900 space-y-1">
                  <p className="font-bold">Important CSV Format Requirements:</p>
                  <p>
                    Use standard columns:{' '}
                    <code className="bg-blue-100 px-1.5 py-0.5 rounded text-blue-950 font-mono">
                      name,category,description,price,sku,stock,image_url,active
                    </code>
                  </p>
                  <p className="text-blue-800">
                    Pricing must be numerical in PKR. Embedded images are not supported in CSV (use image URLs or leave blank to assign later).
                  </p>
                </div>
              </div>

              <div className="p-6 rounded-2xl border border-dashed border-slate-200 text-center space-y-3 bg-slate-50/50">
                <p className="text-xs text-slate-600">
                  Download our formatted sample template with example apparel and retail items:
                </p>
                <Button
                  onClick={handleDownloadTemplate}
                  variant="outline"
                  className="gap-2 text-xs font-semibold rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50"
                >
                  <Download className="w-4 h-4 text-[#16A34A]" />
                  <span>Download CSV Template (.csv)</span>
                </Button>
              </div>

              <div className="flex justify-end gap-2 pt-2">
                <Button variant="outline" onClick={handleClose} className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 text-xs">
                  Cancel
                </Button>
                <Button
                  onClick={() => setStep(2)}
                  className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white text-xs gap-1.5 shadow-xs font-semibold"
                >
                  <span>Continue to Upload</span>
                  <ArrowRight className="w-3.5 h-3.5" />
                </Button>
              </div>
            </div>
          )}

          {/* STEP 2: Upload CSV File */}
          {step === 2 && (
            <div className="space-y-4">
              <div
                onClick={() => setStep(3)}
                className="p-8 rounded-2xl border-2 border-dashed border-emerald-300 hover:border-[#16A34A] bg-emerald-50/20 text-center cursor-pointer transition-colors space-y-3"
              >
                <div className="w-12 h-12 rounded-full bg-white shadow-xs flex items-center justify-center mx-auto text-[#16A34A]">
                  <UploadCloud className="w-6 h-6" />
                </div>
                <div>
                  <p className="text-sm font-bold text-slate-900">
                    Click to browse or drop your CSV file here
                  </p>
                  <p className="text-xs text-slate-400 mt-1">
                    Supports .csv files up to 5MB (Max 500 rows per batch)
                  </p>
                </div>
                <div className="inline-block text-xs font-semibold px-3 py-1 rounded-lg bg-white border border-slate-200 text-slate-700">
                  Selected demo: {fileName}
                </div>
              </div>

              <div className="flex justify-between gap-2 pt-2">
                <Button
                  variant="outline"
                  onClick={() => setStep(1)}
                  className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 text-xs gap-1.5"
                >
                  <ArrowLeft className="w-3.5 h-3.5" />
                  <span>Back</span>
                </Button>
                <Button
                  onClick={() => setStep(3)}
                  className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white text-xs gap-1.5 shadow-xs font-semibold"
                >
                  <span>Validate & Preview</span>
                  <ArrowRight className="w-3.5 h-3.5" />
                </Button>
              </div>
            </div>
          )}

          {/* STEP 3: Preview & Validate */}
          {step === 3 && (
            <div className="space-y-4">
              {/* Validation Summary */}
              <div className="grid grid-cols-3 gap-3">
                <div className="p-3.5 rounded-xl border border-slate-200 bg-white text-center">
                  <span className="text-[10px] uppercase font-bold text-slate-400 block tracking-wider">
                    Total Rows
                  </span>
                  <span className="text-base font-bold text-slate-900">
                    {sampleCSVRows.length}
                  </span>
                </div>
                <div className="p-3.5 rounded-xl border border-emerald-200 bg-emerald-50 text-center">
                  <span className="text-[10px] uppercase font-bold text-[#16A34A] block tracking-wider">
                    Valid Rows
                  </span>
                  <span className="text-base font-bold text-[#16A34A]">
                    {sampleCSVRows.filter((r) => r.isValid).length}
                  </span>
                </div>
                <div className="p-3.5 rounded-xl border border-slate-200 bg-slate-50 text-center">
                  <span className="text-[10px] uppercase font-bold text-slate-500 block tracking-wider">
                    Invalid Rows
                  </span>
                  <span className="text-base font-bold text-slate-700">0</span>
                </div>
              </div>

              {/* Preview Table */}
              <div className="border border-slate-200 rounded-xl overflow-hidden max-h-48 overflow-y-auto">
                <table className="w-full text-xs text-left">
                  <thead className="bg-slate-50 text-slate-400 uppercase text-[10px] font-bold border-b border-slate-200">
                    <tr>
                      <th className="p-2.5">Product</th>
                      <th className="p-2.5">Category</th>
                      <th className="p-2.5">Price</th>
                      <th className="p-2.5">SKU</th>
                      <th className="p-2.5">Stock</th>
                      <th className="p-2.5 text-right">Validation</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {sampleCSVRows.map((row, idx) => (
                      <tr key={idx} className="hover:bg-slate-50/50">
                        <td className="p-2.5 font-semibold text-slate-900">{row.name}</td>
                        <td className="p-2.5 text-slate-600">{row.category}</td>
                        <td className="p-2.5 font-bold text-slate-900">
                          {formatPKR(row.price)}
                        </td>
                        <td className="p-2.5 font-mono text-[11px] text-slate-400">
                          {row.sku}
                        </td>
                        <td className="p-2.5 text-slate-600">{row.stock}</td>
                        <td className="p-2.5 text-right text-[#16A34A] font-semibold flex items-center justify-end gap-1">
                          <CheckCircle2 className="w-3.5 h-3.5" />
                          <span>Ready</span>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>

              <div className="flex justify-between gap-2 pt-2">
                <Button
                  variant="outline"
                  onClick={() => setStep(2)}
                  className="rounded-xl border-slate-200 text-slate-700 hover:bg-slate-50 text-xs gap-1.5"
                >
                  <ArrowLeft className="w-3.5 h-3.5" />
                  <span>Back</span>
                </Button>
                <Button
                  onClick={handleStartImport}
                  disabled={isImporting}
                  className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white text-xs font-semibold px-5 shadow-xs"
                >
                  {isImporting ? 'Importing Products...' : `Import ${sampleCSVRows.length} Products`}
                </Button>
              </div>
            </div>
          )}

          {/* STEP 4: Import Complete */}
          {step === 4 && (
            <div className="text-center py-6 space-y-4">
              <div className="w-14 h-14 rounded-full bg-emerald-50 text-[#16A34A] border border-emerald-200/60 flex items-center justify-center mx-auto">
                <CheckCircle2 className="w-8 h-8" />
              </div>
              <div>
                <h3 className="text-lg font-bold text-slate-900">
                  Bulk Import Successful!
                </h3>
                <p className="text-xs text-slate-500 mt-1 max-w-sm mx-auto">
                  {sampleCSVRows.length} new items have been imported to your store catalog and synced with WhatsApp AI inventory queries.
                </p>
              </div>
              <Button
                onClick={handleClose}
                className="rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white text-xs font-semibold px-6 shadow-xs"
              >
                Done & View Products
              </Button>
            </div>
          )}
        </div>
      </DialogContent>
    </Dialog>
  );
}
