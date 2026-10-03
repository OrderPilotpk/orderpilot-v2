import { Navigate, useSearchParams } from 'react-router-dom';

export function AiUsageLegacyRedirect() {
  const [searchParams] = useSearchParams();
  const section = searchParams.get('section');

  if (section === 'overview') {
    return <Navigate to="/admin/finance?section=costs" replace />;
  }
  if (section === 'models') {
    return <Navigate to="/admin/settings?section=ai-runtime" replace />;
  }
  if (section === 'diagnostics') {
    return <Navigate to="/admin/ai-monitoring?section=diagnostics" replace />;
  }
  return <Navigate to="/admin/ai-monitoring?section=businesses" replace />;
}
