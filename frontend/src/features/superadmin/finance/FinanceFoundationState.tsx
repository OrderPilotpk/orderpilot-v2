import type { ReactNode } from 'react';
import { ArrowUpRight } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card';

interface FinanceFoundationStateProps {
  title: string;
  description: string;
  actions?: Array<{ label: string; onClick: () => void }>;
  children?: ReactNode;
}

export function FinanceFoundationState({ title, description, actions, children }: FinanceFoundationStateProps) {
  return (
    <Card className="border-line shadow-none">
      <CardHeader className="space-y-1.5 pb-3">
        <CardTitle className="text-base text-ink">{title}</CardTitle>
        <CardDescription className="max-w-2xl text-sm leading-6 text-ink-muted">{description}</CardDescription>
      </CardHeader>
      <CardContent className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        {children && <div className="text-xs text-ink-muted">{children}</div>}
        {actions && (
          <div className="flex flex-wrap gap-2">
            {actions.map((action) => (
              <Button key={action.label} type="button" variant="outline" size="sm" onClick={action.onClick} className="border-line text-ink">
                {action.label} <ArrowUpRight className="ml-1.5 h-3.5 w-3.5" />
              </Button>
            ))}
          </div>
        )}
      </CardContent>
    </Card>
  );
}
