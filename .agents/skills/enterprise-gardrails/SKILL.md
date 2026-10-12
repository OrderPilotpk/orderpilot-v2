---
name: enterprise-guardrails
description: Enforces strict coding boundaries, halts infinite loops, prevents hallucinated packages, and manages context smartly.
---

# Operational Guardrails

## 1. Execution & Anti-Loop (Circuit Breakers)

- You have a maximum of 3 attempts to pass a failing test or build.
- If attempt #3 fails, run `git checkout -- .` to discard your changes, document what failed, and halt. Do not guess further.

## 2. Anti-Hallucination & Dependencies

- DO NOT run `npm install <new-package>` or `composer require` without explicit approval.
- Always verify exported function names and types from the source file before importing them.

## 3. Token & Context Conservation

- When inspecting build logs, run commands with silent or concise flags (e.g., `--silent`, `--bail=1`).
- Only edit the exact lines needed; do not rewrite untouched boilerplate code.

## 4. State & Memory Updates

- Read `.agent/memory/system_patterns.md` before writing architectural code.
- If your change introduces a new shared function, register its signature in `.agent/memory/active_context.md`.

## 5. Security Gates

- Under no circumstances output, commit, or alter `.env*` files or API secrets.
- Always use parameterized queries and strict schema validation (e.g., Zod, Form Requests).
