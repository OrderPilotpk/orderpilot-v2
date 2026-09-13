#!/usr/bin/env python3
"""
MemPalace Helper Utility for OrderPilot v2
Provides CLI tools to search debug drawers, append verbatim error logs,
and verify memory system status.
"""

import sys
import os
import argparse
from datetime import datetime

MEMORY_DIR = os.path.dirname(os.path.abspath(__file__))
DEBUG_LOG_PATH = os.path.join(MEMORY_DIR, "DEBUG_LOG.md")
INDEX_PATH = os.path.join(MEMORY_DIR, "INDEX.md")
DECISIONS_PATH = os.path.join(MEMORY_DIR, "DECISIONS.md")

def check_status():
    print("=== OrderPilot MemPalace Memory Status ===")
    print(f"Memory Dir   : {MEMORY_DIR}")
    print(f"Index File   : {'[OK]' if os.path.exists(INDEX_PATH) else '[MISSING]'}")
    print(f"Debug Log    : {'[OK]' if os.path.exists(DEBUG_LOG_PATH) else '[MISSING]'}")
    print(f"Decisions    : {'[OK]' if os.path.exists(DECISIONS_PATH) else '[MISSING]'}")
    
    # Check if mempalace pip package is installed
    try:
        import mempalace
        print("MemPalace CLI: [INSTALLED] (PyPI package active)")
    except ImportError:
        print("MemPalace CLI: [INFO] Local File-Based Engine (Install via 'pip install mempalace' for full vector search)")

def search_logs(query):
    if not os.path.exists(DEBUG_LOG_PATH):
        print("Error: DEBUG_LOG.md not found.")
        return
    
    print(f"=== Searching DEBUG_LOG.md for: '{query}' ===")
    with open(DEBUG_LOG_PATH, "r", encoding="utf-8") as f:
        content = f.read()

    entries = content.split("### ")
    matches = [e for e in entries if query.lower() in e.lower()]
    
    if not matches:
        print("No matching debug entries found.")
    else:
        print(f"Found {len(matches)} matching entries:\n")
        for m in matches:
            print("### " + m.strip())
            print("-" * 50)

def append_log(component, error, attempted_fix, root_cause, resolution, anti_pattern):
    date_str = datetime.now().strftime("%Y-%m-%d")
    
    # Calculate next Entry ID
    entry_id = "ERR-001"
    if os.path.exists(DEBUG_LOG_PATH):
        with open(DEBUG_LOG_PATH, "r", encoding="utf-8") as f:
            lines = f.readlines()
        ids = [line for line in lines if "Entry ID: ERR-" in line]
        if ids:
            last_num = int(ids[-1].split("Entry ID: ERR-")[1].split()[0])
            entry_id = f"ERR-{last_num + 1:03d}"

    entry_md = f"""
### [{date_str}] Entry ID: {entry_id} | Component: {component}
- **Symptom / Verbatim Error**:
  ```
  {error.strip()}
  ```
- **Attempted Fix**: {attempted_fix.strip()}
- **Root Cause**: {root_cause.strip()}
- **Resolution [SUCCESS]**: {resolution.strip()}
- **Anti-Pattern / Rule Learned**: {anti_pattern.strip()}
"""
    
    with open(DEBUG_LOG_PATH, "a", encoding="utf-8") as f:
        f.write(entry_md)

    print(f"[OK] Appended entry {entry_id} to DEBUG_LOG.md successfully.")

def main():
    parser = argparse.ArgumentParser(description="MemPalace Helper Script for OrderPilot v2")
    subparsers = parser.add_subparsers(dest="command")

    # Status command
    subparsers.add_parser("status", help="Check status of memory files")

    # Search command
    search_parser = subparsers.add_parser("search", help="Search debug logs for keywords")
    search_parser.add_argument("query", help="Query text to search for")

    # Log command
    log_parser = subparsers.add_parser("log", help="Append a new error log entry")
    log_parser.add_argument("--component", required=True, help="Component tag (e.g. @w-backend, @w-frontend, @w-baileys, @w-n8n)")
    log_parser.add_argument("--error", required=True, help="Verbatim error message")
    log_parser.add_argument("--fix", required=True, help="Attempted fix description")
    log_parser.add_argument("--cause", required=True, help="Root cause explanation")
    log_parser.add_argument("--resolution", default="Resolved", help="Resolution details")
    log_parser.add_argument("--rule", default="Follow Anti-Loop protocol", help="Anti-pattern rule learned")

    args = parser.parse_args()

    if args.command == "status":
        check_status()
    elif args.command == "search":
        search_logs(args.query)
    elif args.command == "log":
        append_log(args.component, args.error, args.fix, args.cause, args.resolution, args.rule)
    else:
        parser.print_help()

if __name__ == "__main__":
    main()
