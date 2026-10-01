import { useNavigate } from 'react-router-dom';
import { FinanceFoundationState } from './FinanceFoundationState';

export function FinanceCosts() {
  const navigate = useNavigate();

  return <FinanceFoundationState title="Costs" description="OrderPilot AI and provider costs will be consolidated here without mixing them with restaurant charges." actions={[{ label: 'Open current AI & Platform Costs', onClick: () => navigate('/admin/ai-usage') }]} />;
}
