import { ReconnectController } from '../src/reconnectController';
import assert from 'assert';

async function runReconnectControllerTests() {
  console.log('Running Baileys Reconnect Controller & Generation Fencing Tests...');

  // 1. Exponential Backoff & Jitter Bounds
  {
    const controller = new ReconnectController({
      initialDelayMs: 100,
      backoffFactor: 2,
      maxDelayMs: 1000,
      maxJitterMs: 50,
      maxRetries: 5,
    });

    const d0 = controller.calculateDelay(0);
    assert(d0 >= 100 && d0 <= 150, `d0 was ${d0}, expected [100, 150]`);

    const d1 = controller.calculateDelay(1);
    assert(d1 >= 200 && d1 <= 250, `d1 was ${d1}, expected [200, 250]`);

    const d2 = controller.calculateDelay(2);
    assert(d2 >= 400 && d2 <= 450, `d2 was ${d2}, expected [400, 450]`);

    const d3 = controller.calculateDelay(3);
    assert(d3 >= 800 && d3 <= 850, `d3 was ${d3}, expected [800, 850]`);

    const d4 = controller.calculateDelay(4); // 1600 capped at 1000 + jitter
    assert(d4 >= 1000 && d4 <= 1050, `d4 was ${d4}, expected [1000, 1050]`);

    console.log('✓ 1. Exponential backoff calculation and jitter bounds verified');
  }

  // 2. Single Owned Timer & Reconnect Replacement
  {
    const controller = new ReconnectController({
      initialDelayMs: 50,
      backoffFactor: 1,
      maxDelayMs: 50,
      maxJitterMs: 0,
      maxRetries: 10,
    });

    let executedGen: number[] = [];
    const sessionId = 'test_sess_timer_replace';

    controller.scheduleReconnect(sessionId, (gen) => {
      executedGen.push(gen);
    });

    // Schedule second reconnect immediately before first fires
    controller.scheduleReconnect(sessionId, (gen) => {
      executedGen.push(gen);
    });

    await new Promise((resolve) => setTimeout(resolve, 100));

    // Only the second timer callback should have executed
    assert.strictEqual(executedGen.length, 1, 'Only one timer callback should execute');
    console.log('✓ 2. Scheduling replacement cancels prior pending timer (single owned timer)');
  }

  // 3. Generation Fencing & Stale Callback Discard
  {
    const controller = new ReconnectController({
      initialDelayMs: 60,
      backoffFactor: 1,
      maxDelayMs: 60,
      maxJitterMs: 0,
      maxRetries: 10,
    });

    let executed = false;
    const sessionId = 'test_sess_generation';

    controller.scheduleReconnect(sessionId, () => {
      executed = true;
    });

    // Advance generation (e.g., manual reconnect or new socket)
    controller.cancel(sessionId);

    await new Promise((resolve) => setTimeout(resolve, 100));

    assert.strictEqual(executed, false, 'Callback from superseded generation must not execute');
    console.log('✓ 3. Generation fencing discards callbacks from superseded generations');
  }

  // 4. Session Termination Blocks Reconnection
  {
    const controller = new ReconnectController({
      initialDelayMs: 40,
      maxJitterMs: 0,
      maxRetries: 5,
    });

    let executed = false;
    const sessionId = 'test_sess_terminate';

    controller.scheduleReconnect(sessionId, () => {
      executed = true;
    });

    // Delete session terminates controller
    controller.terminate(sessionId);
    assert.strictEqual(controller.isTerminated(sessionId), true);

    const sched = controller.scheduleReconnect(sessionId, () => {});
    assert.strictEqual(sched.scheduled, false, 'Terminated session must reject scheduling');

    await new Promise((resolve) => setTimeout(resolve, 80));
    assert.strictEqual(executed, false, 'Pending callback must not run after termination');

    console.log('✓ 4. Session termination cancels timers and blocks subsequent reconnect scheduling');
  }

  // 5. Max Retries Exhaustion & State Threshold
  {
    const controller = new ReconnectController({
      initialDelayMs: 10,
      maxDelayMs: 10,
      maxJitterMs: 0,
      maxRetries: 3,
    });

    const sessionId = 'test_sess_max_retries';

    const r1 = controller.scheduleReconnect(sessionId, () => {});
    assert.strictEqual(r1.scheduled, true);
    assert.strictEqual(r1.retryCount, 1);

    const r2 = controller.scheduleReconnect(sessionId, () => {});
    assert.strictEqual(r2.scheduled, true);
    assert.strictEqual(r2.retryCount, 2);

    const r3 = controller.scheduleReconnect(sessionId, () => {});
    assert.strictEqual(r3.scheduled, true);
    assert.strictEqual(r3.retryCount, 3);

    // 4th attempt exceeds maxRetries (3)
    const r4 = controller.scheduleReconnect(sessionId, () => {});
    assert.strictEqual(r4.scheduled, false);
    assert.strictEqual(r4.maxRetriesExceeded, true);
    assert.strictEqual(r4.retryCount, 3);

    console.log('✓ 5. Maximum retry limit bounds retries and signals maxRetriesExceeded');
  }

  // 6. Reset on Successful Connection
  {
    const controller = new ReconnectController({
      initialDelayMs: 10,
      maxJitterMs: 0,
      maxRetries: 3,
    });

    const sessionId = 'test_sess_reset';

    controller.scheduleReconnect(sessionId, () => {});
    controller.scheduleReconnect(sessionId, () => {});
    assert.strictEqual(controller.getRetryCount(sessionId), 2);

    // Successful connection event received
    controller.reset(sessionId);
    assert.strictEqual(controller.getRetryCount(sessionId), 0, 'Retry count must reset to 0');

    // Should be able to schedule again from retry 0
    const nextSched = controller.scheduleReconnect(sessionId, () => {});
    assert.strictEqual(nextSched.scheduled, true);
    assert.strictEqual(nextSched.retryCount, 1);

    console.log('✓ 6. Successful connection resets retry counter');
  }

  // 7. SessionManager ReconnectController Integration
  {
    const fs = await import('fs');
    const path = await import('path');
    const { SessionManager } = await import('../src/sessionManager');
    const { WebhookDispatcher } = await import('../src/webhook');

    const testDir = path.join(__dirname, 'tmp_sess_reconnect_test');
    if (fs.existsSync(testDir)) {
      fs.rmSync(testDir, { recursive: true, force: true });
    }
    fs.mkdirSync(testDir, { recursive: true });

    try {
      const dispatcher = new WebhookDispatcher('http://localhost:9999/webhook', 'secret');
      const manager = new SessionManager(testDir, dispatcher, 'test-secret');
      const rCtrl = manager.getReconnectController();
      assert(rCtrl instanceof ReconnectController, 'SessionManager must expose ReconnectController');

      const sessionId = 'sess_integration_test';
      const sessionPath = path.join(testDir, sessionId);
      fs.mkdirSync(sessionPath, { recursive: true });

      // Simulate a pending reconnect timer scheduled on rCtrl
      let timerFired = false;
      rCtrl.scheduleReconnect(sessionId, () => {
        timerFired = true;
      });

      // Call deleteSession - must cancel timer and terminate
      await manager.deleteSession(sessionId);
      assert.strictEqual(rCtrl.isTerminated(sessionId), true, 'deleteSession must terminate reconnectController state');

      await new Promise((resolve) => setTimeout(resolve, 50));
      assert.strictEqual(timerFired, false, 'Pending reconnect timer must not fire after deleteSession');

      console.log('✓ 7. SessionManager integration cancels reconnect timer and terminates state on deleteSession');
    } finally {
      if (fs.existsSync(testDir)) {
        fs.rmSync(testDir, { recursive: true, force: true });
      }
    }
  }

  console.log('\nALL RECONNECT CONTROLLER & GENERATION FENCING TESTS PASSED! ✓');
}

runReconnectControllerTests().catch((err) => {
  console.error('Test failed:', err);
  process.exit(1);
});

