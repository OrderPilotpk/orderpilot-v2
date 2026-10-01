import { useNavigate } from 'react-router-dom';
import { FinanceFoundationState } from './FinanceFoundationState';

export function FinanceOverview() {
  const navigate = useNavigate();

  return (
    <FinanceFoundationState
      title="Finance overview"
      description="Finance overview is being consolidated from restaurant billing and internal cost records."
      actions={[
        { label: 'Open Commercial Billing', onClick: () => navigate('/admin/commercial-billing') },
        { label: 'Open AI & Platform Costs', onClick: () => navigate('/admin/ai-usage') },
      ]}
    />
  );
}
