import { useState, useRef, ChangeEvent, useMemo } from 'react';
import * as XLSX from 'xlsx';
import { useCatalog } from '../../hooks/useCatalog';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from '../../components/ui/dialog';
import { Button } from '../../components/ui/button';
import { formatPKR } from '../../lib/utils';
import { Download, UploadCloud, CheckCircle2, FileText, ArrowRight, ArrowLeft, AlertCircle, Layers } from 'lucide-react';

interface CSVImportDialogProps {
  isOpen: boolean;
  onClose: () => void;
}

interface ParsedCSVRow {
  name: string;
  category: string;
  price: number;
  description: string;
  aliases: string;
  ingredients: string;
  spiceLevel: string;
  dietaryType: string;
  servingSize: string;
  prepTimeMinutes: number;
}

export interface GroupedAddOn {
  name: string;
  price: number;
  variations?: Array<{ id: string; name: string; price: number }>;
}

export interface GroupedMenuItem {
  name: string;
  category: string;
  price: number;
  description: string;
  aliases: string[];
  ingredients: string[];
  spiceLevel: string;
  dietaryType: string;
  servingSize: string;
  prepTimeMinutes: number;
  variants: Array<{ name: string; price_override: number; sort_order: number }>;
  addOns: GroupedAddOn[];
}

export function isAddonCategory(cat: string): boolean {
  if (!cat) return false;
  const clean = cat.trim().toLowerCase();
  return (
    /^(extra\s*)?add-?ons?$|^extras?$/i.test(clean) ||
    clean.includes('addon') ||
    clean.includes('add-on') ||
    clean.includes('extra addon')
  );
}

export function groupCSVRowsToMenuItems(rows: ParsedCSVRow[]): GroupedMenuItem[] {
  const sizeSuffixRegex = /\s*[-–—:]\s*(small|medium|large|jumbo|half|full|regular|single|double|family|1\s*person|2\s*persons|\d+\s*pcs|\d+\s*inch)\s*$/i;

  const addOnGroupMap = new Map<string, {
    baseName: string;
    prices: number[];
    variations: Array<{ id: string; name: string; price: number }>;
  }>();

  const mainRows: ParsedCSVRow[] = [];

  for (const r of rows) {
    if (isAddonCategory(r.category)) {
      let cleanName = r.name.trim();
      let variantName = r.servingSize ? r.servingSize.trim() : '';

      const match = cleanName.match(sizeSuffixRegex);
      if (match) {
        const extractedSize = match[1].trim();
        cleanName = cleanName.replace(sizeSuffixRegex, '').trim();
        if (!variantName || variantName === '1 Person' || /^\d+\s*pcs$/i.test(variantName)) {
          variantName = extractedSize.charAt(0).toUpperCase() + extractedSize.slice(1);
        }
      }

      const key = cleanName.toLowerCase();
      let addonGroup = addOnGroupMap.get(key);
      if (!addonGroup) {
        addonGroup = {
          baseName: cleanName,
          prices: [],
          variations: [],
        };
        addOnGroupMap.set(key, addonGroup);
      }

      if (r.price) addonGroup.prices.push(r.price);

      if (variantName && variantName.toLowerCase() !== cleanName.toLowerCase()) {
        if (!addonGroup.variations.some((v) => v.name.toLowerCase() === variantName.toLowerCase())) {
          addonGroup.variations.push({
            id: `var_${Date.now()}_${Math.random().toString(36).substr(2, 4)}`,
            name: variantName,
            price: r.price || 0,
          });
        }
      }
    } else {
      mainRows.push(r);
    }
  }

  const collectedAddOns: GroupedAddOn[] = Array.from(addOnGroupMap.values()).map((g) => {
    const basePrice = g.prices.length > 0 ? Math.min(...g.prices) : 0;
    return {
      name: g.baseName,
      price: basePrice,
      variations: g.variations.length > 0 ? g.variations : undefined,
    };
  });

  const rowsToGroup = mainRows.length > 0 ? mainRows : rows;
  const isFallbackOnlyAddons = mainRows.length === 0;

  const groupedMap = new Map<string, {
    baseName: string;
    category: string;
    description: string;
    aliases: Set<string>;
    ingredients: Set<string>;
    spiceLevel: string;
    dietaryType: string;
    servingSizes: Set<string>;
    prepTimeMinutes: number;
    variants: Array<{ name: string; price: number }>;
  }>();

  for (const r of rowsToGroup) {
    let cleanName = r.name.trim();
    let variantName = r.servingSize ? r.servingSize.trim() : '';

    const match = cleanName.match(sizeSuffixRegex);
    if (match) {
      const extractedSize = match[1].trim();
      cleanName = cleanName.replace(sizeSuffixRegex, '').trim();
      if (!variantName || variantName === '1 Person') {
        variantName = extractedSize.charAt(0).toUpperCase() + extractedSize.slice(1);
      }
    }

    const categoryKey = (r.category || 'General').trim().toLowerCase();
    const groupKey = `${categoryKey}:::${cleanName.toLowerCase()}`;

    let group = groupedMap.get(groupKey);
    if (!group) {
      group = {
        baseName: cleanName,
        category: (r.category || 'General').trim(),
        description: r.description ? r.description.trim() : '',
        aliases: new Set(r.aliases ? r.aliases.split(/[;,]/).map((s) => s.trim()).filter(Boolean) : [cleanName]),
        ingredients: new Set(r.ingredients ? r.ingredients.split(/[;,]/).map((s) => s.trim()).filter(Boolean) : []),
        spiceLevel: r.spiceLevel || 'mild',
        dietaryType: r.dietaryType || 'halal',
        servingSizes: new Set(),
        prepTimeMinutes: r.prepTimeMinutes || 15,
        variants: [],
      };
      groupedMap.set(groupKey, group);
    }

    if (!group.description && r.description) group.description = r.description.trim();

    if (variantName) {
      group.servingSizes.add(variantName);
      if (!group.variants.some((v) => v.name.toLowerCase() === variantName.toLowerCase())) {
        group.variants.push({
          name: variantName,
          price: r.price,
        });
      }
    } else {
      if (!group.variants.some((v) => v.price === r.price)) {
        group.variants.push({
          name: 'Regular',
          price: r.price,
        });
      }
    }
  }

  const addOnsForItems = isFallbackOnlyAddons ? [] : collectedAddOns;

  return Array.from(groupedMap.values()).map((g) => {
    const hasVariants = g.variants.length > 1;
    const basePrice = g.variants.length > 0 ? Math.min(...g.variants.map((v) => v.price)) : 0;
    const servingSizeStr = Array.from(g.servingSizes).join(', ') || '1 Person';

    return {
      name: g.baseName,
      category: g.category,
      price: basePrice,
      description: g.description,
      aliases: Array.from(g.aliases),
      ingredients: Array.from(g.ingredients),
      spiceLevel: g.spiceLevel,
      dietaryType: g.dietaryType,
      servingSize: servingSizeStr,
      prepTimeMinutes: g.prepTimeMinutes,
      variants: hasVariants
        ? g.variants.map((v, idx) => ({
            name: v.name,
            price_override: v.price,
            sort_order: idx,
          }))
        : [],
      addOns: addOnsForItems,
    };
  });
}

export function CSVImportDialog({ isOpen, onClose }: CSVImportDialogProps) {
  const { bulkImport } = useCatalog();
  const fileInputRef = useRef<HTMLInputElement | null>(null);

  const [step, setStep] = useState<1 | 2 | 3 | 4>(1);
  const [fileName, setFileName] = useState<string>('');
  const [parsedRows, setParsedRows] = useState<ParsedCSVRow[]>([]);
  const [parseError, setParseError] = useState<string | null>(null);
  const [isImporting, setIsImporting] = useState(false);

  const groupedItems = useMemo(() => groupCSVRowsToMenuItems(parsedRows), [parsedRows]);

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

  const parseFileContent = (data: ArrayBuffer): ParsedCSVRow[] => {
    const workbook = XLSX.read(data, { type: 'array' });
    if (!workbook.SheetNames || workbook.SheetNames.length === 0) return [];

    const rows: ParsedCSVRow[] = [];

    for (const sheetName of workbook.SheetNames) {
      const worksheet = workbook.Sheets[sheetName];
      if (!worksheet) continue;

      const isGenericSheet = /^sheet\s*\d+$/i.test(sheetName.trim()) || /^menu$/i.test(sheetName.trim());
      const tabCategoryName = isGenericSheet ? '' : sheetName.trim();

      const rawJson: Record<string, any>[] = XLSX.utils.sheet_to_json(worksheet, { defval: '' });
      let sheetRowsCount = 0;

      if (rawJson.length > 0) {
        for (const rawRow of rawJson) {
          const normalized: Record<string, string> = {};
          for (const key of Object.keys(rawRow)) {
            const cleanKey = key.toLowerCase().replace(/[^a-z0-9]/g, '');
            normalized[cleanKey] = String(rawRow[key] ?? '').trim();
          }

          const findVal = (...keywords: string[]) => {
            const matchingKey = Object.keys(normalized).find((k) =>
              keywords.some((kw) => k.includes(kw))
            );
            return matchingKey ? normalized[matchingKey] : '';
          };

          const name = findVal('name', 'title', 'item', 'dish');
          if (!name) continue;

          const rawPrice = findVal('price', 'cost', 'rate', 'pkr', 'amount');
          const price = parseFloat(rawPrice.replace(/[^0-9.]/g, '')) || 0;

          const explicitCat = findVal('category', 'cat', 'group', 'section');
          const category = (explicitCat || tabCategoryName || 'General').trim();

          const description = findVal('description', 'desc', 'detail');
          const aliases = findVal('alias', 'aliases', 'keyword');
          const ingredients = findVal('ingredient', 'ingredients');
          const spiceLevel = findVal('spice') || 'mild';
          const dietaryType = findVal('dietary', 'diet') || 'halal';
          const servingSize = findVal('serving', 'size', 'portion') || '1 Person';
          const prepTimeRaw = findVal('prep', 'time');
          const prepTimeMinutes = parseInt(prepTimeRaw) || 15;

          rows.push({
            name,
            category,
            price,
            description,
            aliases,
            ingredients,
            spiceLevel,
            dietaryType,
            servingSize,
            prepTimeMinutes,
          });
          sheetRowsCount++;
        }
      }

      // Fallback Strategy 2 for this sheet if named headers matched 0 rows
      if (sheetRowsCount === 0) {
        const matrix: any[][] = XLSX.utils.sheet_to_json(worksheet, { header: 1, defval: '' });
        if (matrix.length > 1) {
          const headerRow = matrix[0].map((h) => String(h).toLowerCase().replace(/[^a-z0-9]/g, ''));
          const findIndex = (...keys: string[]) => headerRow.findIndex((h) => keys.some((k) => h.includes(k)));

          const nameIdx = findIndex('name', 'title', 'item', 'dish') !== -1 ? findIndex('name', 'title', 'item', 'dish') : 0;
          const catIdx = findIndex('category', 'cat', 'group');
          const priceIdx = findIndex('price', 'cost', 'rate', 'pkr') !== -1 ? findIndex('price', 'cost', 'rate', 'pkr') : 2;
          const descIdx = findIndex('description', 'desc', 'detail');
          const aliasIdx = findIndex('alias', 'aliases', 'keyword');

          for (let i = 1; i < matrix.length; i++) {
            const col = matrix[i];
            if (!col || col.length === 0) continue;
            const name = String(col[nameIdx] || '').trim();
            if (!name) continue;

            const rawPrice = String(col[priceIdx] || '0').replace(/[^0-9.]/g, '');
            const price = parseFloat(rawPrice) || 0;
            const explicitCat = catIdx !== -1 && catIdx < col.length ? String(col[catIdx]).trim() : '';
            const category = (explicitCat || tabCategoryName || 'General').trim();
            const description = descIdx !== -1 && descIdx < col.length ? String(col[descIdx]).trim() : '';
            const aliases = aliasIdx !== -1 && aliasIdx < col.length ? String(col[aliasIdx]).trim() : '';

            rows.push({
              name,
              category,
              price,
              description,
              aliases,
              ingredients: '',
              spiceLevel: 'mild',
              dietaryType: 'halal',
              servingSize: '1 Person',
              prepTimeMinutes: 15,
            });
          }
        }
      }
    }

    return rows;
  };

  const processFile = (file: File) => {
    setFileName(file.name);
    setParseError(null);

    const reader = new FileReader();
    reader.onload = (e) => {
      try {
        const buffer = e.target?.result as ArrayBuffer;
        const rows = parseFileContent(buffer);
        if (rows.length === 0) {
          setParseError('No valid menu items found in the file. Please check column headers (Name, Category, Price).');
          setParsedRows([]);
        } else {
          setParsedRows(rows);
          setParseError(null);
        }
      } catch (err: any) {
        setParseError('Failed to parse spreadsheet file. Please ensure it is a valid CSV or Excel (.xlsx) file.');
        setParsedRows([]);
      }
    };
    reader.readAsArrayBuffer(file);
  };

  const handleFileSelect = (e: ChangeEvent<HTMLInputElement>) => {
    const files = e.target.files;
    if (files && files.length > 0) {
      processFile(files[0]);
    }
  };

  const handleDragOver = (e: React.DragEvent) => {
    e.preventDefault();
  };

  const handleDrop = (e: React.DragEvent) => {
    e.preventDefault();
    if (e.dataTransfer.files && e.dataTransfer.files.length > 0) {
      processFile(e.dataTransfer.files[0]);
    }
  };

  const handleStartImport = async () => {
    if (groupedItems.length === 0) return;
    setIsImporting(true);
    try {
      await bulkImport(
        groupedItems.map((r) => ({
          name: r.name,
          categoryId: '', // catalogApi will resolve/create category by categoryName
          categoryName: r.category || 'General',
          price: r.price,
          description: r.description,
          isAvailable: true,
          variants: r.variants.map((v, i) => ({
            id: `v_${i + 1}`,
            name: v.name,
            price: v.price_override,
            price_override: v.price_override,
            sort_order: i,
          })),
          aiDetails: {
            aliases: r.aliases.length > 0 ? r.aliases : [r.name],
            ingredients: r.ingredients.length > 0 ? r.ingredients : ['Fresh Ingredients'],
            spiceLevel: (['none', 'mild', 'medium', 'hot'].includes(r.spiceLevel) ? r.spiceLevel : 'mild') as any,
            dietaryType: (['halal', 'vegetarian', 'non_vegetarian', 'vegan', 'other'].includes(r.dietaryType) ? r.dietaryType : 'halal') as any,
            servingSize: r.servingSize || '1 Person',
            prepTimeMinutes: r.prepTimeMinutes || 15,
            variants: r.variants.map((v, i) => ({
              id: `v_${i + 1}`,
              name: v.name,
              price: v.price_override,
              price_override: v.price_override,
              sort_order: i,
            })),
            addOns: (r.addOns || []).map((a, i) => ({
              id: `add_${i + 1}`,
              name: a.name,
              price: a.price,
              variations: a.variations && a.variations.length > 0 ? a.variations : undefined,
            })),
          },
        }))
      );
      setStep(4);
    } catch (err: any) {
      setParseError(err?.message || 'Failed to import items. Please try again.');
    } finally {
      setIsImporting(false);
    }
  };

  const handleClose = () => {
    setStep(1);
    setFileName('');
    setParsedRows([]);
    setParseError(null);
    onClose();
  };

  return (
    <Dialog open={isOpen} onOpenChange={(open) => !open && handleClose()}>
      <DialogContent className="max-w-2xl">
        <DialogHeader>
          <DialogTitle>Import Menu via CSV / Excel</DialogTitle>
          <p className="text-xs text-brand-muted">
            Step {step} of 4: {step === 1 && 'Download Template'}
            {step === 2 && 'Upload File'}
            {step === 3 && 'Preview & Validate'}
            {step === 4 && 'Import Complete'}
          </p>
        </DialogHeader>

        {/* Hidden File Input */}
        <input
          type="file"
          ref={fileInputRef}
          accept=".csv,.xlsx,.xls,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel"
          onChange={handleFileSelect}
          className="hidden"
        />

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
            <div
              onDragOver={handleDragOver}
              onDrop={handleDrop}
              onClick={() => fileInputRef.current?.click()}
              className="p-8 border-2 border-dashed border-brand-border rounded-xl text-center bg-brand-bg/40 hover:bg-brand-bg/80 transition-colors cursor-pointer"
            >
              <UploadCloud className="w-10 h-10 text-brand-primary mx-auto mb-3" />
              <h4 className="text-sm font-semibold text-brand-navy">
                Click to browse or drag and drop your CSV or Excel file here
              </h4>
              <p className="text-xs text-brand-muted mt-1">
                Standard .csv, .xlsx, or .xls spreadsheet format accepted
              </p>
              <div className="mt-4">
                <Button size="sm" variant="outline" type="button" onClick={(e) => { e.stopPropagation(); fileInputRef.current?.click(); }}>
                  Browse Files
                </Button>
              </div>
            </div>

            {parseError && (
              <div className="p-3 rounded-lg border border-red-200 bg-red-50 text-red-700 text-xs flex items-center gap-2">
                <AlertCircle className="w-4 h-4 text-red-600 shrink-0" />
                <span>{parseError}</span>
              </div>
            )}

            {fileName && parsedRows.length > 0 && (
              <div className="p-3 rounded-lg border border-brand-border bg-white flex items-center justify-between text-xs">
                <div className="flex items-center gap-2">
                  <FileText className="w-4 h-4 text-brand-primary" />
                  <span className="font-semibold text-brand-navy">{fileName}</span>
                  <span className="text-brand-muted">({parsedRows.length} rows → {groupedItems.length} menu items ready)</span>
                </div>
                <span className="text-status-success-text font-bold">Valid Format</span>
              </div>
            )}

            <div className="flex justify-between pt-2">
              <Button variant="outline" onClick={() => setStep(1)} className="gap-1.5">
                <ArrowLeft className="w-4 h-4" />
                <span>Back</span>
              </Button>
              <Button
                onClick={() => setStep(3)}
                disabled={parsedRows.length === 0}
                className="gap-2"
              >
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
                Validation passed: {parsedRows.length} rows grouped into {groupedItems.length} menu items.
              </p>
              <span className="text-xs font-semibold px-2 py-0.5 rounded-full bg-status-success-bg text-status-success-text">
                All Rows Valid & Grouped
              </span>
            </div>

            <div className="border border-brand-border rounded-xl overflow-hidden text-xs bg-white max-h-64 overflow-y-auto">
              <div className="grid grid-cols-4 bg-brand-bg p-2.5 font-bold text-brand-navy border-b border-brand-border sticky top-0">
                <span>Item Name</span>
                <span>Category</span>
                <span>Variations & Add-ons</span>
                <span className="text-right">Starting Price (PKR)</span>
              </div>
              {groupedItems.map((r, i) => (
                <div
                  key={i}
                  className="grid grid-cols-4 p-2.5 border-b border-brand-border/40 last:border-0 items-center"
                >
                  <span className="font-semibold text-brand-navy truncate">{r.name}</span>
                  <span className="text-brand-muted truncate">{r.category}</span>
                  <div className="truncate text-[11px] space-y-0.5">
                    {r.variants.length > 0 ? (
                      <span className="inline-flex items-center gap-1 font-medium text-brand-primary bg-brand-primary/10 px-1.5 py-0.5 rounded">
                        <Layers className="w-3 h-3 shrink-0" />
                        {r.variants.length} Sizes ({r.variants.map((v) => v.name).join(', ')})
                      </span>
                    ) : (
                      <span className="text-brand-muted">{r.servingSize}</span>
                    )}
                    {r.addOns && r.addOns.length > 0 && (
                      <div className="text-[10px] text-emerald-600 font-medium">
                        + {r.addOns.length} Add-on{r.addOns.length > 1 ? 's' : ''} ({r.addOns.map((a) => a.name).join(', ')})
                      </div>
                    )}
                  </div>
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
                disabled={isImporting || groupedItems.length === 0}
                className="font-bold gap-2"
              >
                <span>{isImporting ? 'Importing Menu...' : `Import ${groupedItems.length} Menu Items`}</span>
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
                {groupedItems.length} menu items with size variations ({parsedRows.length} spreadsheet rows) have been added to your catalog and indexed for WhatsApp AI ordering.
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
