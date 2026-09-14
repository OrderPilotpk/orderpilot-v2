#!/usr/bin/env node
/**
 * MemPalace Helper Utility for OrderPilot v2 (Node.js version)
 * Provides CLI tools to search debug drawers, append verbatim error logs,
 * and verify memory system status without requiring Python.
 */

const fs = require('fs');
const path = require('path');

const MEMORY_DIR = __dirname;
const DEBUG_LOG_PATH = path.join(MEMORY_DIR, 'DEBUG_LOG.md');
const INDEX_PATH = path.join(MEMORY_DIR, 'INDEX.md');
const DECISIONS_PATH = path.join(MEMORY_DIR, 'DECISIONS.md');

function checkStatus() {
  console.log('=== OrderPilot MemPalace Memory Status ===');
  console.log(`Memory Dir   : ${MEMORY_DIR}`);
  console.log(`Index File   : ${fs.existsSync(INDEX_PATH) ? '[OK]' : '[MISSING]'}`);
  console.log(`Debug Log    : ${fs.existsSync(DEBUG_LOG_PATH) ? '[OK]' : '[MISSING]'}`);
  console.log(`Decisions    : ${fs.existsSync(DECISIONS_PATH) ? '[OK]' : '[MISSING]'}`);

  if (fs.existsSync(DEBUG_LOG_PATH)) {
    const content = fs.readFileSync(DEBUG_LOG_PATH, 'utf-8');
    const entries = content.match(/###\s+\[/g) || [];
    console.log(`Logged Drawers: ${entries.length} entries recorded`);
  }
  console.log('Engine       : Active (Node.js MemPalace Engine)');
}

function searchLogs(query) {
  if (!fs.existsSync(DEBUG_LOG_PATH)) {
    console.error('Error: DEBUG_LOG.md not found.');
    return;
  }

  console.log(`=== Searching DEBUG_LOG.md for: '${query}' ===\n`);
  const content = fs.readFileSync(DEBUG_LOG_PATH, 'utf-8');
  const sections = content.split('### ');
  const matches = sections.filter((sec) => sec.toLowerCase().includes(query.toLowerCase()));

  if (matches.length === 0) {
    console.log('No matching debug entries found.');
    return;
  }

  console.log(`Found ${matches.length} matching entries:\n`);
  matches.forEach((m) => {
    console.log('### ' + m.trim());
    console.log('-'.repeat(60));
  });
}

function appendLog(component, error, attemptedFix, rootCause, resolution, antiPattern) {
  const dateStr = new Date().toISOString().split('T')[0];
  let entryId = 'ERR-001';

  if (fs.existsSync(DEBUG_LOG_PATH)) {
    const content = fs.readFileSync(DEBUG_LOG_PATH, 'utf-8');
    const matches = [...content.matchAll(/Entry ID:\s*(?:ERR|FEAT|SETUP)-(\d+)/g)];
    if (matches.length > 0) {
      const lastNum = parseInt(matches[matches.length - 1][1], 10);
      entryId = `ERR-${String(lastNum + 1).padStart(3, '0')}`;
    }
  }

  const entryMd = `
### [${dateStr}] Entry ID: ${entryId} | Component: ${component}
- **Symptom / Verbatim Error**:
  \`\`\`
  ${error.trim()}
  \`\`\`
- **Attempted Fix**: ${attemptedFix.trim()}
- **Root Cause**: ${rootCause.trim()}
- **Resolution [SUCCESS]**: ${resolution.trim()}
- **Anti-Pattern / Rule Learned**: ${antiPattern.trim()}
`;

  fs.appendFileSync(DEBUG_LOG_PATH, entryMd, 'utf-8');
  console.log(`[OK] Appended entry ${entryId} to DEBUG_LOG.md successfully.`);
}

const args = process.argv.slice(2);
const command = args[0];

if (!command || command === 'status') {
  checkStatus();
} else if (command === 'search') {
  const query = args[1];
  if (!query) {
    console.error('Usage: node mempalace_helper.js search <keyword>');
    process.exit(1);
  }
  searchLogs(query);
} else if (command === 'log') {
  const getArg = (flag) => {
    const idx = args.indexOf(flag);
    return idx !== -1 && args[idx + 1] ? args[idx + 1] : '';
  };
  const component = getArg('--component') || '@w-backend';
  const error = getArg('--error') || 'Manual user logged incident';
  const fix = getArg('--fix') || 'Investigated and patched';
  const cause = getArg('--cause') || 'Identified';
  const resolution = getArg('--resolution') || 'Resolved';
  const rule = getArg('--rule') || 'Follow Anti-Loop protocol';

  appendLog(component, error, fix, cause, resolution, rule);
} else {
  console.log('Usage:');
  console.log('  node MEMORY/mempalace_helper.js status');
  console.log('  node MEMORY/mempalace_helper.js search <keyword>');
  console.log('  node MEMORY/mempalace_helper.js log --component <comp> --error <msg> --fix <fix> --cause <cause>');
}
