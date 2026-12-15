import express, { Request, Response, NextFunction } from 'express';
import cors from 'cors';
import dotenv from 'dotenv';
import { logger } from './logger';
import { WebhookDispatcher } from './webhook';
import { SessionManager } from './sessionManager';

dotenv.config();

const port = Number(process.env.PORT) || 3001;
const secret = process.env.GATEWAY_SECRET || '';
const webhookUrl = process.env.LARAVEL_WEBHOOK_URL || 'http://localhost:8000/api/internal/v1/whatsapp/events';
const sessionsDir = process.env.SESSIONS_DIR || './sessions';

if (!secret) {
  logger.error('CRITICAL: GATEWAY_SECRET environment variable is missing. Gateway cannot start securely. Exiting.');
  process.exit(1);
}

const dispatcher = new WebhookDispatcher(webhookUrl, secret);
const sessionManager = new SessionManager(sessionsDir, dispatcher);

const app = express();
// Gateway is strictly backend-to-backend internal microservice; open CORS is disabled
// app.use(cors());
app.use(express.json());

// Internal Secret Auth Middleware
function authMiddleware(req: Request, res: Response, next: NextFunction) {
  const reqSecret = req.header('X-Gateway-Secret');
  if (req.path === '/internal/health') {
    return next();
  }
  if (!reqSecret || reqSecret !== secret) {
    logger.warn({ ip: req.ip, path: req.path }, 'Unauthorized internal API call');
    return res.status(401).json({ error: 'Unauthorized gateway access' });
  }
  next();
}

app.use(authMiddleware);

// Health check
app.get('/internal/health', (_req: Request, res: Response) => {
  res.json({
    status: 'healthy',
    gateway_secret_configured: !!secret,
    timestamp: new Date().toISOString(),
    service: 'orderpilot-whatsapp-gateway',
  });
});

// Initialize / Connect Session
app.post('/internal/sessions', async (req: Request, res: Response) => {
  const { sessionId } = req.body;
  if (!sessionId) {
    return res.status(400).json({ error: 'sessionId is required' });
  }

  try {
    const session = await sessionManager.createSession(sessionId);
    res.json({ data: session });
  } catch (err: any) {
    logger.error({ sessionId, err: err?.message }, 'Failed to initialize session');
    res.status(500).json({ error: err?.message || 'Failed to initialize session' });
  }
});

// Get Session Status
app.get('/internal/sessions/:sessionId', (req: Request, res: Response) => {
  const { sessionId } = req.params;
  const session = sessionManager.getSessionInfo(sessionId);

  if (!session) {
    return res.json({
      data: {
        sessionId,
        status: 'disconnected',
        phone: null,
        qr: null,
      },
    });
  }

  res.json({ data: session });
});

// Reconnect Session
app.post('/internal/sessions/:sessionId/reconnect', async (req: Request, res: Response) => {
  const { sessionId } = req.params;
  try {
    const session = await sessionManager.reconnectSession(sessionId);
    res.json({ data: session });
  } catch (err: any) {
    res.status(500).json({ error: err?.message || 'Failed to reconnect session' });
  }
});

// Delete / Disconnect Session
app.delete('/internal/sessions/:sessionId', async (req: Request, res: Response) => {
  const { sessionId } = req.params;
  try {
    await sessionManager.deleteSession(sessionId);
    res.json({ success: true });
  } catch (err: any) {
    res.status(500).json({ error: err?.message || 'Failed to delete session' });
  }
});

// Send Outbound Message
app.post('/internal/sessions/:sessionId/messages', async (req: Request, res: Response) => {
  const { sessionId } = req.params;
  const { toPhone, targetJid, to, content, mediaUrl, mediaType, mimeType, originalName, caption, clientMessageId } = req.body;
  const target = targetJid || to || toPhone;

  if (!target || (!content && !mediaUrl)) {
    return res.status(400).json({ error: 'target recipient and content or mediaUrl are required' });
  }

  try {
    const result = await sessionManager.sendMessage(sessionId, target, content, clientMessageId, { mediaUrl, mediaType, mimeType, originalName, caption });
    res.json({ data: result });
  } catch (err: any) {
    logger.error({ sessionId, target, err: err?.message }, 'Outbound message sending failed');
    res.status(500).json({ error: err?.message || 'Failed to send WhatsApp message' });
  }
});

// Mark an inbound message as read and show "typing..." to that customer (best effort, never an error for the caller)
app.post('/internal/sessions/:sessionId/typing', async (req: Request, res: Response) => {
  const { sessionId } = req.params;
  const { messageId } = req.body || {};
  if (!messageId || typeof messageId !== 'string') {
    return res.status(400).json({ error: 'messageId is required' });
  }
  try {
    const shown = await sessionManager.showTyping(sessionId, messageId);
    res.json({ data: { shown } });
  } catch (err: any) {
    res.json({ data: { shown: false } });
  }
});

// Get Profile Picture
app.get('/internal/sessions/:sessionId/profile-picture', async (req: Request, res: Response) => {
  const { sessionId } = req.params;
  const target = (req.query.target || req.query.jid || req.query.phone) as string;

  if (!target) {
    return res.status(400).json({ error: 'target parameter is required' });
  }

  try {
    const result = await sessionManager.getProfilePicture(sessionId, target);
    res.json({ data: result });
  } catch (err: any) {
    res.status(500).json({ error: err?.message || 'Failed to fetch profile picture' });
  }
});

// Get Presence
app.get('/internal/sessions/:sessionId/presence', async (req: Request, res: Response) => {
  const { sessionId } = req.params;
  const target = (req.query.target || req.query.jid || req.query.phone) as string;

  if (!target) {
    return res.status(400).json({ error: 'target parameter is required' });
  }

  try {
    const result = await sessionManager.getPresence(sessionId, target);
    res.json({ data: result });
  } catch (err: any) {
    res.status(500).json({ error: err?.message || 'Failed to fetch presence' });
  }
});

// Start Server
app.listen(port, async () => {
  logger.info(`OrderPilot WhatsApp Gateway listening on port ${port}`);
  await sessionManager.initExistingSessions();
});
