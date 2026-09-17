import * as React from 'react';
import { Search } from 'lucide-react';
import { cn } from '../../lib/utils';

interface SearchInputProps extends React.InputHTMLAttributes<HTMLInputElement> {
  shortcut?: string;
}

export const SearchInput = React.forwardRef<HTMLInputElement, SearchInputProps>(
  ({ className, shortcut, ...props }, ref) => {
    return (
      <div className="relative flex items-center w-full">
        <Search className="absolute left-3.5 w-4 h-4 text-slate-400 pointer-events-none" />
        <input
          ref={ref}
          type="text"
          className={cn(
            'w-full h-11 pl-10 pr-12 rounded-xl border border-slate-200 bg-white text-sm text-slate-900 placeholder:text-slate-400 focus:border-[#16A34A] focus:ring-1 focus:ring-[#16A34A] focus:outline-none transition-all shadow-xs',
            className
          )}
          {...props}
        />
        {shortcut && (
          <span className="absolute right-3 px-1.5 py-0.5 rounded-md border border-slate-200 bg-slate-100 text-[10px] font-mono text-slate-500 hidden sm:inline-block pointer-events-none">
            {shortcut}
          </span>
        )}
      </div>
    );
  }
);
SearchInput.displayName = 'SearchInput';
