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
        <Search className="absolute left-3.5 w-4 h-4 text-brand-placeholder pointer-events-none" />
        <input
          ref={ref}
          type="text"
          className={cn(
            'w-full h-10 pl-10 pr-12 rounded-xl border border-brand-border bg-white text-sm text-brand-slate placeholder:text-brand-placeholder focus:border-brand-primary focus:ring-2 focus:ring-brand-primary/15 focus:outline-none transition-all shadow-subtle',
            className
          )}
          {...props}
        />
        {shortcut && (
          <span className="absolute right-3 px-1.5 py-0.5 rounded border border-brand-border bg-brand-bg text-[10px] font-mono text-brand-muted hidden sm:inline-block pointer-events-none">
            {shortcut}
          </span>
        )}
      </div>
    );
  }
);
SearchInput.displayName = 'SearchInput';
