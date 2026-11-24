import * as React from 'react';
import { Search } from 'lucide-react';
import { cn } from '../../lib/utils';

interface SearchInputProps extends React.InputHTMLAttributes<HTMLInputElement> {
  shortcut?: string;
}

/**
 * The shared search box: a magnifier, a 44px field on the design tokens, and an optional keyboard shortcut hint.
 * When there is no visible label it is named by `aria-label`, falling back to its placeholder.
 */
export const SearchInput = React.forwardRef<HTMLInputElement, SearchInputProps>(
  ({ className, shortcut, ...props }, ref) => {
    return (
      <div className="relative flex w-full items-center">
        <Search className="pointer-events-none absolute left-3.5 h-4 w-4 text-ink-subtle" aria-hidden="true" />
        <input
          ref={ref}
          type="text"
          aria-label={props['aria-label'] ?? (typeof props.placeholder === 'string' ? props.placeholder : 'Search')}
          className={cn(
            'h-11 w-full rounded-lg border border-line-strong bg-paper pl-10 pr-12 text-base text-ink transition-colors placeholder:text-ink-subtle hover:border-ink-subtle focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 sm:text-sm',
            className
          )}
          {...props}
        />
        {shortcut && (
          <kbd className="pointer-events-none absolute right-3 hidden rounded border border-line bg-counter px-1.5 py-0.5 font-sans text-xs text-ink-muted sm:inline-block">
            {shortcut}
          </kbd>
        )}
      </div>
    );
  }
);
SearchInput.displayName = 'SearchInput';
