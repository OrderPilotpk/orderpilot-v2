import { useEffect, useState } from 'react';
import { Loader2, ShieldCheck } from 'lucide-react';
import QRCode from 'qrcode';
import { authApi } from '../../api/auth.api';
import { useWorkspaceStore } from '../../store/workspace.store';
import { Button } from '../../components/ui/button';
import { Input } from '../../components/ui/input';
import { Card } from '../../components/ui/card';

/** Shown to a superadmin who has not set up the authenticator app yet; the superadmin area opens after it. */
export function TwoFactorSetupPage() {
  const { setUser } = useWorkspaceStore();
  const [secret, setSecret] = useState('');
  const [qr, setQr] = useState('');
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [recoveryCodes, setRecoveryCodes] = useState<string[] | null>(null);

  useEffect(() => {
    let cancelled = false;
    authApi
      .twoFactorSetup()
      .then(async (setup) => {
        if (cancelled) return;
        setSecret(setup.secret);
        setQr(await QRCode.toDataURL(setup.otpauth_uri, { margin: 1, width: 192 }));
      })
      .catch((err: any) => !cancelled && setError(err.message || 'Could not start the setup.'));
    return () => {
      cancelled = true;
    };
  }, []);

  const confirm = async (event: React.FormEvent) => {
    event.preventDefault();
    setBusy(true);
    setError(null);
    try {
      setRecoveryCodes(await authApi.twoFactorEnable(code.trim()));
    } catch (err: any) {
      setError(err.message || 'That code is not right.');
    } finally {
      setBusy(false);
    }
  };

  const finish = () => setUser({ two_factor_setup_required: false });

  return (
    <div className="min-h-screen flex items-center justify-center p-4 text-brand-slate">
      <Card className="w-full max-w-[460px] p-7 space-y-4">
        <div className="flex items-center gap-2 text-brand-navy">
          <ShieldCheck className="w-5 h-5" />
          <h1 className="text-lg font-bold">Secure the superadmin account</h1>
        </div>

        {recoveryCodes ? (
          <>
            <p className="text-sm">
              Two-factor sign-in is on. Save these recovery codes somewhere safe (a password manager). Each works once if you lose your phone.
              They are shown only now.
            </p>
            <ul className="grid grid-cols-2 gap-2 font-mono text-sm bg-slate-50 rounded-lg p-3" aria-label="Recovery codes">
              {recoveryCodes.map((c) => (
                <li key={c}>{c}</li>
              ))}
            </ul>
            <Button variant="navy" className="w-full" onClick={finish}>
              I saved them, continue
            </Button>
          </>
        ) : (
          <form onSubmit={confirm} className="space-y-4">
            <p className="text-sm">
              1. Install an authenticator app (Google Authenticator, Microsoft Authenticator, Authy). 2. Scan this code, or type the key. 3. Enter the 6-digit code it shows.
            </p>
            {qr ? <img src={qr} alt="Authenticator QR code" className="mx-auto h-48 w-48" /> : !error && <Loader2 className="w-5 h-5 animate-spin mx-auto" />}
            {secret && (
              <p className="text-center text-xs text-brand-muted">
                Key: <span className="font-mono select-all">{secret}</span>
              </p>
            )}
            <Input aria-label="Authenticator code" autoComplete="one-time-code" placeholder="123456" value={code} onChange={(e) => setCode(e.target.value)} />
            {error && <p className="text-xs text-status-danger">{error}</p>}
            <Button type="submit" variant="navy" className="w-full" disabled={busy || !secret || code.trim().length < 6}>
              {busy ? 'Checking...' : 'Turn on two-factor sign-in'}
            </Button>
          </form>
        )}
      </Card>
    </div>
  );
}
